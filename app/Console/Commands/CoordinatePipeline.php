<?php

namespace App\Console\Commands;

use App\Application\Pipeline\Automation;
use App\Lib\Pii\RedactionPlanner as Plan;
use App\Models\PiiRedaction;
use App\Models\ReviewItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CoordinatePipeline extends Command
{
    protected $signature = 'pipeline:coordinate {--limit=20}';

    protected $description = 'Discover withheld failures, dispatch due pipeline checks and recover interrupted attempts';

    public function handle(Automation $automation): int
    {
        $limit = max(1, (int) $this->option('limit'));
        DB::transaction(fn () => $this->discoverFailedFiles($automation, $limit), 3);
        $count = $automation->dispatch($limit);
        $this->line("Dispatched $count pipeline tasks.");

        return self::SUCCESS;
    }

    /** Backfill publications predating pipeline tasks. Workers check authorization and original bytes under the document lock. */
    private function discoverFailedFiles(Automation $automation, int $limit): void
    {
        $files = DB::table('redaction_files as candidate')
            ->join('pii_redactions as redaction', 'redaction.id', '=', 'candidate.redaction_id')
            ->join('document_decisions as decision', 'decision.id', '=', 'redaction.decision_id')
            ->join('document_revisions as revision', 'revision.id', '=', 'redaction.revision_id')
            ->join('document_heads as head', 'head.document_id', '=', 'redaction.document_id')
            ->join('documents', 'documents.id', '=', 'redaction.document_id')
            ->join('files', 'files.id', '=', 'candidate.file_id')
            ->where('candidate.publication_status', 'failed_withheld')
            ->whereIn('candidate.action', [Plan::ACTION_REDACT_PDF, Plan::ACTION_CONVERT_AND_REDACT,
                Plan::ACTION_RENDER_AND_REDACT, Plan::ACTION_REWRITE_TEXT])
            ->whereColumn('files.document_id', 'redaction.document_id')
            ->whereColumn('files.location', 'candidate.original_location')
            ->where('files.original_withheld', true)->whereNotNull('files.original_private_location')->whereNull('files.redacted_location')
            ->whereNull('documents.removed_at')
            ->whereColumn('head.current_id', 'revision.id')->whereColumn('head.published_id', 'revision.id')->whereNull('head.transition')
            ->whereColumn('revision.document_id', 'redaction.document_id')->where('revision.needs_review', false)
            ->whereColumn('decision.revision_id', 'revision.id')->whereColumn('decision.document_id', 'redaction.document_id')
            ->where('decision.decision', ReviewItem::DECISION_REDACT)->where('decision.outcome', 'published')->whereNull('decision.superseded_at')
            ->where('redaction.text_status', PiiRedaction::STATUS_APPLIED)
            ->whereIn('redaction.files_status', [PiiRedaction::STATUS_FAILED, PiiRedaction::STATUS_PARTIAL])
            ->whereNull('redaction.reverted_at')->whereNull('redaction.revert_requested_at')
            // A newer private preview belongs to its operator. Existing tasks retain their retry budget and review state.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('redaction_files as newer')
                ->whereColumn('newer.redaction_id', 'candidate.redaction_id')->whereColumn('newer.file_id', 'candidate.file_id')
                ->whereColumn('newer.id', '>', 'candidate.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('pipeline_tasks as task')->where('task.kind', 'file')
                ->whereColumn('task.redaction_id', 'candidate.redaction_id')->whereColumn('task.file_id', 'candidate.file_id'))
            ->orderBy('candidate.id')->limit($limit)->lockForUpdate()
            ->get(['redaction.document_id', 'redaction.revision_id', 'candidate.redaction_id', 'candidate.file_id']);

        foreach ($files as $file) {
            $automation->schedule($file->document_id, $file->revision_id, 'file',
                "file:{$file->redaction_id}:{$file->file_id}", $file->redaction_id, $file->file_id);
        }
    }
}
