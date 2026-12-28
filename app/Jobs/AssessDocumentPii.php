<?php

namespace App\Jobs;

use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Application\Pipeline\Workflow;
use App\Lib\Compliance\ReviewQueue;
use App\Lib\Pii\Assessor;
use App\Models\Document;
use App\Models\PiiExtraction;
use App\Models\PipelineTask;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class AssessDocumentPii implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    // Legacy jobs already in the database queue have only a document ID.
    public ?int $extractionId = null;

    public function __construct(public int $documentId, ?int $extractionId = null)
    {
        $this->extractionId = $extractionId;
    }

    public function uniqueId(): string
    {
        return $this->documentId.':'.($this->extractionId ?? 'latest');
    }

    // The scheduler also dispatches missing assessments. Allow recovery if the queued job is lost.
    public function uniqueFor(): int
    {
        return max(1, (int)config('pii.requeue_after_minutes')) * 60;
    }

    public function handle(Assessor $assessor): void
    {
        // A concurrent recheck can hold the lock for a whole model call.
        // Leave the missing assessment eligible for the next pii:enqueue
        // pass without blocking this worker or spending a failure attempt.
        app(DocumentLock::class)->run($this->documentId, function () use ($assessor) {
            if ($this->extractionId === null) {
                $document = Document::whereNull('removed_at')->find($this->documentId);
                if ($document && ($assessment = $assessor->assess($document))) {
                    app(ReviewQueue::class)->flagAssessment($assessment);
                }
                return;
            }

            // After a failure only the coordinator can consume the retry budget.
            $existing = PipelineTask::where('extraction_id', $this->extractionId)->where('kind', 'assessment')->first();
            if ($existing && !in_array($existing->status, ['done', 'superseded'], true)) {
                return;
            }
            try {
                $this->retryAssessment();
            } catch (\Throwable) {
                $row = PiiExtraction::where('document_id', $this->documentId)->findOrFail($this->extractionId);
                PipelineTask::updateOrCreate([
                    'task_key' => PipelineTask::key($this->documentId, null, 'assessment', (string)$row->id),
                ], [
                    'kind' => 'assessment', 'document_id' => $this->documentId, 'revision_id' => $row->revision_id,
                    'extraction_id' => $row->id, 'status' => 'retry', 'attempts' => 1,
                    'available_at' => now()->addMinutes(5), 'error' => 'assessment', 'notified_at' => null,
                ]);
            }
        }, wait: $this->extractionId === null);
    }

    /** Called under the document lock by the original job and the durable retry worker. */
    public function retryAssessment(): string
    {
        $document = Document::whereNull('removed_at')->find($this->documentId);
        if (!$document || !$this->extractionId) {
            return 'superseded';
        }
        $revision = app(Revisions::class)->current($document);
        $row = $document->piiExtractions()->whereNull('superseded_at')
            ->whereIn('status', [PiiExtraction::STATUS_DONE, PiiExtraction::STATUS_TOO_LARGE])
            ->find($this->extractionId);
        if (!$row) {
            return 'superseded';
        }
        if (!Assessor::matches($row, $revision)) {
            $row->update(['superseded_at' => now()]);
            return 'superseded';
        }
        $output = app(Workflow::class)->run($revision, ['assess'], [
            'extraction' => $row->id, 'actor' => $row->origin(),
        ]);
        if (Assessor::latestUsableExtraction($document)?->id === $row->id) {
            $assessment = $row->assessments()->findOrFail($output['assess']['assessment_id']);
            app(ReviewQueue::class)->flagAssessment($assessment);
        }
        return 'done';
    }
}
