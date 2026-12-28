<?php

namespace App\Application\Pipeline;

use App\Application\Documents\Revisions;
use App\Jobs\ExtractDocumentPii;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Extractor;
use App\Models\Document;
use App\Models\PiiExtraction;
use App\Models\PipelineTask;
use App\Models\TakedownRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Recheck eligibility in the worker before preparing a revision for full detection. */
final class PrepareAnalysis
{
    public function __construct(private Revisions $revisions, private RepairCoverage $repair) {}

    /** Keep discovery set-based. No storage reads, parsing or model calls in the scheduler. */
    public static function eligible(): Builder
    {
        $targets = DB::table('document_remote_states as rs')->select('rs.document_id')
            ->whereRaw('rs.personal_data_restriction = 1')
            ->whereExists(fn($q) => $q->selectRaw('1')->from('documents as active')
                ->whereColumn('active.id', 'rs.document_id')->where('active.visible', true))
            ->unionAll(DB::table('takedown_requests')->select('document_id')->where('status', TakedownRequest::STATUS_PENDING))
            ->unionAll(DB::table('document_heads')->select('document_id')->whereColumn('current_id', '!=', 'published_id'));

        return Document::whereNull('removed_at')->where(function ($query) use ($targets) {
            $query->whereIn('id', $targets);
            // A positive starting ID opts in a wider cohort. Unset by default.
            $from = (int)config('pii.scan_from_id');
            if ($from > 0) {
                $query->orWhere(fn($q) => $q->where('visible', true)->where('restriction', 'Avalik')->where('id', '>=', $from));
            }
        });
    }

    public function request(int $documentId): PipelineTask
    {
        $revision = $this->revisions->head($documentId)?->current_id;
        $cursor = $revision ? Extractor::parseCursor($revision) : 0;
        $config = Extractor::configuration();
        $task = PipelineTask::firstOrCreate([
            'task_key' => PipelineTask::key($documentId, $revision, 'coverage', "$config:$cursor"),
        ], [
            'document_id' => $documentId, 'revision_id' => $revision, 'kind' => 'coverage',
            'configuration' => $config, 'parse_cursor' => $cursor, 'available_at' => now(),
        ]);
        // A flag can be withdrawn after dispatch, then reinstated for the same input.
        if (in_array($task->status, ['superseded', 'done'], true)) {
            PipelineTask::whereKey($task->id)->where('status', $task->status)->update([
                'status' => 'pending', 'attempts' => 0, 'available_at' => now(), 'error' => null, 'notified_at' => null,
            ]);
            $task->refresh();
        }
        return $task;
    }

    public function run(PipelineTask $task): string
    {
        $document = self::eligible()->find($task->document_id);
        if (!$document || $task->configuration !== Extractor::configuration()) {
            return 'superseded';
        }
        $head = $this->revisions->head($document->id);
        if ($head?->transition || $document->piiRedactions()->whereNull('reverted_at')
            ->where(fn($q) => $q->where('text_status', 'pending')->orWhere('files_status', 'pending'))->exists()) {
            // Do not change the evidence under an authorization awaiting publication.
            return 'deferred';
        }
        $revision = $this->revisions->current($document);
        if ($task->revision_id && $task->revision_id !== $revision->id) {
            return 'superseded';
        }
        if (!$task->revision_id) {
            $task->update(['revision_id' => $revision->id]);
        }
        try {
            $result = $this->repair->run($revision, $task->attempts);
        } finally {
            // A failed attempt can itself have appended evidence. Its own cursor
            // must not cause another unbounded sequence of automatic attempts.
            $task->update(['parse_cursor' => Extractor::parseCursor($revision->id)]);
        }
        if ($result !== 'done') {
            return $result;
        }
        $current = Assessor::forRevision($revision);
        if ($current?->full_run && !$current->hasPartialEvidence() && !$current->page_check_required
            && $current->configuration === $task->configuration && $current->parse_cursor === $task->parse_cursor
            && !$document->piiExtractions()->where('revision_id', $revision->id)->currentVersion()
                ->where('full_run', true)->whereNull('superseded_at')->where('id', '>', $current->id)->exists()) {
            return 'done';
        }

        $takedown = $document->takedownRequests()->where('status', TakedownRequest::STATUS_PENDING)->exists();
        if (!$takedown && Extractor::tokensUsedToday() >= config('pii.daily_token_cap')) {
            return 'deferred';
        }

        $origin = $takedown ? PiiExtraction::REQUESTED_BY_TAKEDOWN : PiiExtraction::REQUESTED_BY_WORKER;
        DB::transaction(function () use ($document, $revision, $origin, $task) {
            // Preserve a predecessor's model responses. A pending row pinned to
            // different input can no longer be run on this repaired revision.
            $document->piiExtractions()->where('revision_id', $revision->id)->where('status', 'pending')
                ->where(fn($q) => $q->where('parse_cursor', '!=', $task->parse_cursor)
                    ->orWhere('configuration', '!=', $task->configuration))
                ->update(['status' => 'superseded', 'superseded_at' => now(), 'finished_at' => now()]);
            $row = Extractor::request($document, $origin);
            if (!$row->queued_at) {
                $row->update(['queued_at' => now(), 'automatic' => $row->requested_by === PiiExtraction::REQUESTED_BY_WORKER]);
                ExtractDocumentPii::dispatch($row->id)->afterCommit();
            }
        }, 3);
        return 'done';
    }
}
