<?php

namespace App\Application\Pipeline;

use App\Application\Decisions\Authorization;
use App\Application\Documents\Revisions;
use App\Application\Publication\Publication;
use App\Application\Publication\VerifyExposure;
use App\Application\Redaction\VerifyRedaction;
use App\Lib\Compliance\DecisionException;
use App\Lib\Pii\RedactionPlanner as Plan;
use App\Models\ComplianceAction;
use App\Models\Document;
use App\Models\PiiRedaction;
use App\Models\PipelineTask;
use App\Models\RedactionFile;

/** The task runner holds the document lock and owns the retry budget. */
final class PublicationChecks
{
    public function __construct(
        private Revisions $revisions,
        private Authorization $authorization,
        private VerifyRedaction $verify,
        private Publication $publication,
        private Workflow $workflow,
        private VerifyExposure $exposure,
    ) {
    }

    public function file(PipelineTask $task): string
    {
        $id = $task->file_id;
        $key = "file:{$task->redaction_id}:{$id}";
        if ($task->kind !== 'file' || ! $task->id || ! $id || ! $task->revision_id || ! $task->redaction_id
            || $task->task_key !== PipelineTask::key($task->document_id, $task->revision_id, 'file', $key)) {
            return 'superseded';
        }

        $head = $this->revisions->head($task->document_id);
        $row = PiiRedaction::where('document_id', $task->document_id)->where('revision_id', $task->revision_id)->find($task->redaction_id);
        if (! $row?->isActive() || $head?->current_id !== $task->revision_id || $head->published_id !== $task->revision_id
            || $row->document->isRemoved() || $row->revert_requested_at || $row->decision?->outcome !== 'published') {
            return 'superseded';
        }
        $file = $row->document->files()->find($id);
        $action = $row->plan['files'][$id]['action'] ?? null;
        if (! $file?->isWithheld() || ! $file->original_private_location || ! $action
            || in_array($action, [Plan::ACTION_KEEP, Plan::ACTION_WITHHOLD], true)) {
            return 'superseded';
        }
        // Ignore private attempts when determining what was actually published.
        $attempts = RedactionFile::where('redaction_id', $row->id)->where('file_id', $id)->latest('id');
        $published = (clone $attempts)->where('publication_status', '!=', 'private')->first();
        if ($published?->publication_status !== 'failed_withheld' || $published->action !== $action) {
            return 'superseded';
        }

        $latest = $attempts->first();
        if ($latest->id !== $published->id && ($latest->details['retry_task_id'] ?? null) !== $task->id) {
            return 'review';
        }
        $transition = $head->transition;
        if ($transition && ! str_starts_with($transition, $key.':')) {
            return 'retry';
        }
        try {
            $this->authorization->check($row);
        } catch (DecisionException) {
            return $transition ? 'review' : 'superseded';
        }

        try {
            // A completed external operation may precede the database commit.
            // Resume it with the original candidate, never a new destination.
            if (! $transition) {
                $this->revisions->original($row->revision->files[$id]);
                $outputs = $this->workflow->run($row->revision, ['generate', 'verify'], [
                    'redaction' => $row->id, 'file' => $id, 'actor' => 'worker', 'withhold_failed_files' => true,
                    'retry_task_id' => $task->id, 'force' => $latest->id === $published->id,
                ]);
                if ($outputs['generate']['failed'] || $outputs['verify']['failed']) {
                    return 'retry';
                }
            }

            $candidate = $this->verify->verified($row, $id);
            if (($candidate->details['retry_task_id'] ?? null) !== $task->id || ! $candidate->candidate_location
                || $candidate->action !== $action || $candidate->publication_status !== 'private'
                || $candidate->original_location !== $file->location
                || ($transition && $transition !== $key.':'.$candidate->id)) {
                return 'review';
            }
            $this->publication->recoverFile($row, $file, $candidate, function () use ($row, $id, $candidate) {
                $retryable = array_filter($row->plan['files'], fn ($entry) => ! in_array($entry['action'], [Plan::ACTION_KEEP, Plan::ACTION_WITHHOLD], true));
                $remaining = $row->document->files()->whereIn('id', array_keys($retryable))->whereNull('redacted_location')->count();
                $row->files_status = $remaining ? PiiRedaction::STATUS_PARTIAL : PiiRedaction::STATUS_APPLIED;
                $row->appendLog('file', 'published', ['file_id' => $id, 'candidate_id' => $candidate->id]);
                $row->save();
                ComplianceAction::create([
                    'review_item_id' => $row->decision->review_item_id, 'document_id' => $row->document_id,
                    'effect' => 'file_republished', 'actor' => 'worker',
                    'result' => ['redaction_id' => $row->id, 'file_id' => $id, 'candidate_id' => $candidate->id],
                ]);
            });
        } catch (DecisionException) {
            return 'review';
        }

        return 'done';
    }

    public function exposure(PipelineTask $task): string
    {
        $document = Document::find($task->document_id);
        $head = $this->revisions->head($task->document_id);
        if ($task->kind !== 'exposure' || ! $document || $document->isRemoved() !== ($task->revision_id === null)
            || $head?->published_id !== $task->revision_id) {
            return 'superseded';
        }
        if ($head?->transition) {
            return 'retry';
        }
        $report = $this->exposure->run($document);
        ComplianceAction::create([
            'document_id' => $document->id, 'effect' => 'exposure_checked', 'actor' => 'worker',
            'result' => [
                'task_id' => $task->id, 'attempt' => $task->attempts, 'revision_id' => $task->revision_id,
                'page' => $report['page']['outcome'], 'follow_up' => $report['follow_up'],
                'objects' => array_count_values(array_column($report['objects'], 'outcome')),
            ],
        ]);

        return $report['follow_up'] ? 'retry' : 'done';
    }
}
