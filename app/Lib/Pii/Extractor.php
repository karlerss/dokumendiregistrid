<?php

namespace App\Lib\Pii;

use App\Application\Detection\BuildDocumentContent;
use App\Application\Detection\RunDetectors;
use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Application\Parsing\ParseFile;
use App\Application\Parsing\RunOcr;
use App\Application\Pipeline\PrepareAnalysis;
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
    public const PROMPT_VERSION = 2;

    public static function configuration(): string
    {
        return Revisions::digest([
            BuildDocumentContent::VERSION, ParseFile::VERSION, ParseFile::options(), RunOcr::VERSION, RunOcr::options(),
            array_map([RunDetectors::class, 'configuration'], RunDetectors::DEFAULTS),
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
        return PrepareAnalysis::eligible()
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('pipeline_tasks as t')
                    ->leftJoin('document_heads as h', 'h.document_id', '=', 't.document_id')
                    ->whereColumn('t.document_id', 'documents.id')->where('t.kind', 'coverage')
                    ->where('t.configuration', self::configuration())
                    ->where(fn($q) => $q->whereColumn('t.revision_id', 'h.current_id')
                        ->orWhere(fn($q) => $q->whereNull('t.revision_id')->whereNull('h.current_id')))
                    ->where(fn($q) => $q->whereIn('t.status', ['pending', 'queued', 'running', 'retry'])
                        ->orWhere(fn($q) => $q->where('t.status', 'review')->whereNotExists(function ($newer) {
                            $newer->selectRaw('1')->from('file_parse_results as f')
                                ->whereColumn('f.revision_id', 'h.current_id')->whereColumn('f.id', '>', 't.parse_cursor')
                                ->where(fn($q) => $q->where('f.stage', 'parse')->orWhere('f.status', '!=', 'unsupported'));
                        })));
            })
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('pii_extractions as e')
                    ->leftJoin('document_heads as h', 'h.document_id', '=', 'e.document_id')
                    ->whereColumn('e.document_id', 'documents.id')
                    ->whereNull('e.superseded_at')
                    ->where('e.full_run', true)->where('e.page_check_required', false)
                    // An older matching configuration cannot mask a more recent full result.
                    ->whereNotExists(fn($q) => $q->selectRaw('1')->from('pii_extractions as newer')
                        ->whereColumn('newer.document_id', 'e.document_id')->whereColumn('newer.revision_id', 'e.revision_id')
                        ->whereColumn('newer.id', '>', 'e.id')->where('newer.prompt_version', self::PROMPT_VERSION)
                        ->whereNull('newer.superseded_at')->where('newer.full_run', true))
                    ->where('e.status', '!=', PiiExtraction::STATUS_NEEDS_OCR)
                    ->where(fn($q) => $q->whereNull('e.review_reasons')->orWhereJsonDoesntContain('e.review_reasons', 'incomplete_coverage'))
                    // A legacy aggregate extraction cannot certify per-page coverage.
                    ->where(fn($sub) => $sub->where('e.configuration', self::configuration())
                        ->orWhere(fn($q) => $q->whereNull('e.configuration')->whereIn('e.status', ['pending', 'failed'])))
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
            $pending = PiiExtraction::firstOrCreate([
                'document_id' => $document->id, 'revision_id' => $revision->id,
                'prompt_version' => self::PROMPT_VERSION, 'schema_version' => Schema::VERSION,
                'status' => PiiExtraction::STATUS_PENDING,
            ], [
                'model' => config('pii.model'), 'requested_by' => $requestedBy,
                'configuration' => self::configuration(), 'parse_cursor' => self::parseCursor($revision->id),
            ]);
            if ($requestedBy !== PiiExtraction::REQUESTED_BY_WORKER && $pending->requested_by === PiiExtraction::REQUESTED_BY_WORKER) {
                $pending->update(['requested_by' => $requestedBy, 'automatic' => false]);
            }
            return $pending;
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
        // Eloquent persists timestamps in the application's timezone.
        $day = now('UTC')->startOfDay();
        $start = $day->copy()->setTimezone(config('app.timezone'));
        $end = $day->copy()->addDay()->setTimezone(config('app.timezone'));
        $requests = DB::table('pii_model_requests')->where('requested_by', 'worker')
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->sum(DB::raw('input_tokens + output_tokens'));
        $legacy = PiiExtraction::whereNull('content_id')->where('requested_by', 'worker')
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->sum(DB::raw('input_tokens + output_tokens'));
        return (int)$requests + (int)$legacy;
    }

    public function run(PiiExtraction $extraction): void
    {
        app(DocumentLock::class)->run($extraction->document_id, function () use ($extraction) {
            if (!$extraction->fresh() || $extraction->refresh()->status !== PiiExtraction::STATUS_PENDING) {
                return;
            }
            $document = $extraction->document;
            if ($extraction->automatic && !PrepareAnalysis::eligible()->whereKey($extraction->document_id)->exists()) {
                $extraction->update([
                    'status' => PiiExtraction::STATUS_SUPERSEDED, 'superseded_at' => now(), 'finished_at' => now(),
                ]);
                return;
            }
            if (!$document || $document->isRemoved()) {
                return;
            }
            // A worker can die after incrementing attempts and before recording
            // the outcome. A lost final attempt must not trigger another bill.
            if ($extraction->attempts >= PiiExtraction::MAX_ATTEMPTS) {
                $current = app(Revisions::class)->head($document->id)?->current_id;
                $stale = $extraction->revision_id && $extraction->revision_id !== $current;
                $extraction->update([
                    'status' => $stale ? PiiExtraction::STATUS_SUPERSEDED : PiiExtraction::STATUS_FAILED,
                    'superseded_at' => $stale ? now() : null, 'finished_at' => now(),
                    'queued_at' => null, 'error' => $stale ? null : 'interrupted',
                ]);
                return;
            }
            $extraction->update(['started_at' => now(), 'attempts' => $extraction->attempts + 1, 'error' => null]);
            try {
                $revision = app(Revisions::class)->current($document);
                app(Workflow::class)->run($revision, ['detect', 'ground'], [
                    'pending_extraction' => $extraction->id, 'actor' => $extraction->origin(),
                    'detectors' => RunDetectors::DEFAULTS,
                ]);
                $extraction->refresh();
            } catch (\Throwable $e) {
                $extraction->refresh();
                if ($extraction->status !== PiiExtraction::STATUS_PENDING) {
                    return;
                }
                if ($e instanceof \App\Application\Detection\ModelBudgetDeferred) {
                    $extraction->update([
                        'queued_at' => null, 'started_at' => null, 'attempts' => $extraction->attempts - 1,
                    ]);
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
