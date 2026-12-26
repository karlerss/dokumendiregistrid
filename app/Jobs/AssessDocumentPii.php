<?php

namespace App\Jobs;

use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Application\Pipeline\Workflow;
use App\Lib\Compliance\ReviewQueue;
use App\Lib\Pii\Assessor;
use App\Models\Document;
use App\Models\PiiExtraction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class AssessDocumentPii implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    // Legacy jobs already in the database queue have only a document ID.
    public ?int $extractionId = null;

    public function __construct(public int $documentId, ?int $extractionId = null)
    {
        $this->extractionId = $extractionId;
    }

    public function handle(Assessor $assessor): void
    {
        app(DocumentLock::class)->run($this->documentId, function () use ($assessor) {
            $document = Document::whereNull('removed_at')->find($this->documentId);
            if (!$document) {
                return;
            }
            if ($this->extractionId === null) {
                $assessment = $assessor->assess($document);
            } else {
                $revision = app(Revisions::class)->current($document);
                $row = $document->piiExtractions()->whereNull('superseded_at')
                    ->whereIn('status', [PiiExtraction::STATUS_DONE, PiiExtraction::STATUS_TOO_LARGE])
                    ->find($this->extractionId);
                if (!$row) {
                    return;
                }
                if (!Assessor::matches($row, $revision)) {
                    $row->update(['superseded_at' => now()]);
                    return;
                }
                $output = app(Workflow::class)->run($revision, ['assess'], [
                    'extraction' => $row->id, 'actor' => $row->origin(),
                ]);
                $assessment = $row->assessments()->findOrFail($output['assess']['assessment_id']);
                if (Assessor::latestUsableExtraction($document)?->id !== $row->id) {
                    return; // historical analysis never creates an active review item
                }
            }
            if ($assessment) {
                app(ReviewQueue::class)->flagAssessment($assessment);
            }
        });
    }
}
