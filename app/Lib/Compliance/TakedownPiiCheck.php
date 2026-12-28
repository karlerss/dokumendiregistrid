<?php

namespace App\Lib\Compliance;

use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Jobs\ExtractDocumentPii;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Extractor;
use App\Models\Document;
use App\Models\DocumentRevision;
use App\Models\PiiExtraction;

/** A private subset analysis cannot satisfy a takedown's full PII check. */
class TakedownPiiCheck
{
    public function needed(Document $document, bool $dryRun = false): bool
    {
        if ($document->isRemoved()) {
            return false;
        }
        // A dry run must not trigger revision backfill or download originals.
        $head = app(Revisions::class)->head($document->id);
        $revision = $head ? DocumentRevision::findOrFail($head->current_id) : null;
        $results = $document->piiExtractions()->where('revision_id', $revision?->id)
            ->where('full_run', true)->currentVersion()->whereNull('superseded_at');
        if ($pending = (clone $results)->where('status', PiiExtraction::STATUS_PENDING)->first()) {
            return $pending->requested_by === PiiExtraction::REQUESTED_BY_WORKER;
        }
        $latest = $results->whereIn('status', [PiiExtraction::STATUS_DONE, PiiExtraction::STATUS_TOO_LARGE, PiiExtraction::STATUS_NEEDS_OCR])
            ->latest('id')->first();
        if ($latest && $revision && $dryRun) {
            return $latest->parse_cursor !== Extractor::parseCursor($revision->id)
                || ($latest->configuration !== null && $latest->configuration !== Extractor::configuration());
        }
        return !$latest || ($revision && !Assessor::matches($latest, $revision));
    }

    /** The queued extraction, or null when none was needed. */
    public function queue(Document $document): ?PiiExtraction
    {
        return app(DocumentLock::class)->run($document->id, function () use ($document) {
            if ($document->isRemoved()) {
                return null;
            }
            app(Revisions::class)->current($document);
            if (!$this->needed($document)) {
                return null;
            }
            $row = Extractor::request($document, PiiExtraction::REQUESTED_BY_TAKEDOWN);
            if (!$row->queued_at) {
                $row->update(['queued_at' => now()]);
                ExtractDocumentPii::dispatch($row->id);
            }
            return $row;
        });
    }
}
