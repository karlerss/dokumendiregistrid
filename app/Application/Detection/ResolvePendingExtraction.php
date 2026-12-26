<?php

namespace App\Application\Detection;

use App\Application\Documents\Revisions;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\PromptBuilder;
use App\Models\DocumentContent;
use App\Models\DocumentRevision;
use App\Models\PiiExtraction;

/** Pin a scheduled attempt before any model calls, including a resumed run. */
final class ResolvePendingExtraction
{
    public function handle(DocumentRevision $revision, DocumentContent $content, int $id): PiiExtraction
    {
        $row = PiiExtraction::where('document_id', $revision->document_id)
            ->where('status', PiiExtraction::STATUS_PENDING)->findOrFail($id);
        $config = Extractor::configuration();
        $cursor = Extractor::parseCursor($revision->id);
        if (($row->revision_id && $row->revision_id !== $revision->id)
            || app(Revisions::class)->head($revision->document_id)?->current_id !== $revision->id
            || ($row->content_id && $row->content_id !== $content->id)
            || ($row->configuration && ($row->configuration !== $config || $row->parse_cursor !== $cursor))
            || $row->prompt_version !== Extractor::PROMPT_VERSION) {
            $row->update(['status' => PiiExtraction::STATUS_SUPERSEDED, 'superseded_at' => now(), 'finished_at' => now()]);
            throw new \RuntimeException('Queued extraction inputs changed.');
        }
        $row->update([
            'revision_id' => $revision->id, 'content_id' => $content->id,
            'configuration' => $config, 'parse_cursor' => $cursor,
        ]);
        $builder = new PromptBuilder($content);
        if ($builder->needsOcr() && !$builder->hasTextContent()) {
            $row->update(['status' => PiiExtraction::STATUS_NEEDS_OCR, 'finished_at' => now()]);
            throw new \RuntimeException('OCR is required before model extraction.');
        }
        return $row;
    }
}
