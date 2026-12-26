<?php

namespace App\Lib\Pii;

use App\Application\Detection\BuildDocumentContent;
use App\Application\Detection\RunDetectors;
use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Application\Pipeline\Workflow;
use App\Models\Document;
use App\Models\FileParseResult;
use App\Models\DocumentRemoteState;
use App\Models\PiiExtraction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Compatibility workflow for the scheduled and admin extraction jobs. */
class Extractor
{
    public const PROMPT_VERSION = 1;

    public static function configuration(): string
    {
        return Revisions::digest([
            BuildDocumentContent::VERSION,
            array_map([RunDetectors::class, 'configuration'], RunDetectors::ALL),
        ]);
    }

    public static function parseCursor(int $revisionId): int
    {
        return (int) FileParseResult::where('revision_id', $revisionId)
            ->where(fn($q) => $q->where('stage', 'parse')->orWhere('status', '!=', 'unsupported'))
            ->max('id');
    }

    public static function selectionQuery(): Builder
    {
        return Document::query()
            ->where('visible', true)->whereNull('removed_at')
            ->whereIn('id', function ($q) {
                $q->select('document_id')->from('document_remote_states')->whereRaw('personal_data_restriction = 1');
            })
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('pii_extractions as e')
                    ->leftJoin('document_heads as h', 'h.document_id', '=', 'e.document_id')
                    ->whereColumn('e.document_id', 'documents.id')
                    ->whereNull('e.superseded_at')
                    ->where('e.full_run', true)
                    ->where(fn($sub) => $sub->whereNull('e.configuration')->orWhere('e.configuration', self::configuration()))
                    ->whereNotExists(function ($newer) {
                        $newer->selectRaw('1')->from('file_parse_results as f')
                            ->whereColumn('f.revision_id', 'h.current_id')
                            ->whereColumn('f.id', '>', 'e.parse_cursor')
                            ->where(fn($q) => $q->where('f.stage', 'parse')->orWhere('f.status', '!=', 'unsupported'));
                    })
                    ->where(fn($sub) => $sub->whereNull('h.current_id')->orWhereColumn('h.current_id', 'e.revision_id'))
                    ->where('e.prompt_version', self::PROMPT_VERSION);
            })
            ->orderBy('id');
    }

    public static function isFlagged(Document $document): bool
    {
        return DocumentRemoteState::query()->where('document_id', $document->id)->where('personal_data_restriction', true)->exists();
    }

    public static function request(Document $document, string $requestedBy): PiiExtraction
    {
        return app(DocumentLock::class)->run($document->id, function () use ($document, $requestedBy) {
            $revision = app(Revisions::class)->current($document);
            return PiiExtraction::firstOrCreate([
                'document_id' => $document->id, 'revision_id' => $revision->id,
                'prompt_version' => self::PROMPT_VERSION, 'schema_version' => Schema::VERSION,
                'status' => PiiExtraction::STATUS_PENDING,
            ], [
                'model' => config('pii.model'), 'requested_by' => $requestedBy,
                'configuration' => self::configuration(), 'parse_cursor' => self::parseCursor($revision->id),
            ]);
        });
    }

    /** A completed extraction and its subject IDs are immutable, even on an explicit retry. */
    public static function retry(PiiExtraction $row): PiiExtraction
    {
        $pending = self::request($row->document, PiiExtraction::REQUESTED_BY_ADMIN);
        $pending->update(['queued_at' => now(), 'attempts' => 0, 'error' => null]);
        return $pending;
    }

    /** Count requests on the day they ran, including those in an interrupted extraction. */
    public static function tokensUsedToday(): int
    {
        $day = now('UTC')->startOfDay();
        $requests = DB::table('pii_model_requests')->where('requested_by', 'worker')
            ->where('created_at', '>=', $day)->sum(DB::raw('input_tokens + output_tokens'));
        $legacy = PiiExtraction::whereNull('content_id')->where('requested_by', 'worker')
            ->where('created_at', '>=', $day)->sum(DB::raw('input_tokens + output_tokens'));
        return (int)$requests + (int)$legacy;
    }

    public function run(PiiExtraction $extraction): void
    {
        app(DocumentLock::class)->run($extraction->document_id, function () use ($extraction) {
            if (!$extraction->fresh() || $extraction->refresh()->status !== PiiExtraction::STATUS_PENDING) {
                return;
            }
            $document = $extraction->document;
            if (!$document || $document->isRemoved()) {
                return;
            }
            $extraction->update(['started_at' => now(), 'attempts' => $extraction->attempts + 1, 'error' => null]);
            try {
                $revision = app(Revisions::class)->current($document);
                app(Workflow::class)->run($revision, ['detect', 'ground'], [
                    'pending_extraction' => $extraction->id, 'actor' => $extraction->origin(),
                    'detectors' => RunDetectors::ALL,
                ]);
                $extraction->refresh();
            } catch (\Throwable $e) {
                $extraction->refresh();
                if ($extraction->status !== PiiExtraction::STATUS_PENDING) {
                    return;
                }
                $final = $extraction->attempts >= PiiExtraction::MAX_ATTEMPTS;
                $extraction->update([
                    'status' => $final ? PiiExtraction::STATUS_FAILED : PiiExtraction::STATUS_PENDING,
                    'queued_at' => null, 'finished_at' => $final ? now() : null, 'error' => $e::class,
                ]);
            }
        });
    }
}
