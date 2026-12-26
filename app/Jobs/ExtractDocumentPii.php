<?php

namespace App\Jobs;

use App\Application\Documents\DocumentLock;
use App\Application\Pipeline\Automation;
use App\Application\Pipeline\PrepareAnalysis;
use App\Lib\Pii\Extractor;
use App\Models\PiiExtraction;
use App\Models\PipelineTask;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Runs one pending extraction row. Failures are recorded on the row (and
 * re-queued by pii:enqueue up to MAX_ATTEMPTS); the job itself never retries.
 */
class ExtractDocumentPii implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 900;

    public function __construct(public int $extractionId)
    {
    }

    public function handle(Extractor $extractor): void
    {
        $documentId = PiiExtraction::whereKey($this->extractionId)->value('document_id');
        if (!$documentId) {
            return;
        }
        app(DocumentLock::class)->run($documentId, function () use ($extractor, $documentId) {
            $extraction = PiiExtraction::where('status', PiiExtraction::STATUS_PENDING)->find($this->extractionId);
            if (!$extraction) {
                return;
            }
            $extractor->run($extraction);
            $extraction->refresh();
            if ($extraction->full_run && !$extraction->superseded_at) {
                $this->updateReview($extraction);
                // Direct admin and takedown requests can precede page inspection.
                if ($extraction->page_check_required && Extractor::selectionQuery()->whereKey($documentId)->exists()) {
                    app(PrepareAnalysis::class)->request($documentId);
                }
            }
            if (in_array($extraction->status, [PiiExtraction::STATUS_DONE, PiiExtraction::STATUS_TOO_LARGE], true)) {
                AssessDocumentPii::dispatch($extraction->document_id, $extraction->id);
            }
        });
    }

    private function updateReview(PiiExtraction $row): void
    {
        // Incomplete source coverage belongs to the parsing and OCR repair queue.
        $reason = match ($row->status) {
            PiiExtraction::STATUS_FAILED => 'failed',
            PiiExtraction::STATUS_TOO_LARGE => 'too_large',
            PiiExtraction::STATUS_DONE => array_diff($row->review_reasons ?? [], ['incomplete_coverage']) ? 'ambiguous' : null,
            default => null,
        };
        if ($reason !== null) {
            app(Automation::class)->escalate($row->document_id, $row->revision_id, 'detection',
                "extraction:$row->id", $reason, $reason === 'failed' ? $row->attempts : 0);
        } elseif (!$row->hasPartialEvidence()) {
            PipelineTask::where('document_id', $row->document_id)->where('revision_id', $row->revision_id)
                ->where('kind', 'detection')->where('status', 'review')->update(['status' => 'done']);
        }
    }
}
