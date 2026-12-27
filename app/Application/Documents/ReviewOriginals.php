<?php

namespace App\Application\Documents;

use App\Models\Document;
use App\Models\DocumentRevision;
use Illuminate\Support\Str;

/** Private, unpublished files for the development review portal. */
final class ReviewOriginals
{
    /** @return array<int, array> Staged file IDs are negative and scoped to one revision. */
    public function files(Document $document): array
    {
        if (!app()->environment('local') || config('pii.review_originals') !== true
            || config('filesystems.disks.'.config('pii.private_disk').'.driver') !== 'local'
            || $document->isRemoved()) {
            return [];
        }

        // Reading the review copy must never create a revision or fetch public storage.
        $revision = DocumentRevision::query()
            ->join('document_heads as h', 'h.current_id', '=', 'document_revisions.id')
            ->where('h.document_id', $document->id)
            ->where('document_revisions.document_id', $document->id)
            ->whereColumn('h.current_id', '!=', 'h.published_id')
            ->whereNull('h.transition')->where('staged', true)
            ->first(['document_revisions.id', 'document_revisions.files']);

        $files = [];
        foreach ($revision?->files ?? [] as $id => $file) {
            $key = $file['original_private_location'] ?? '';
            if (!is_int($id) || $id >= 0 || ($file['id'] ?? null) !== $id || !empty($file['detached'])
                || !str_starts_with($key, 'originals/') || !Str::isUuid(substr($key, strlen('originals/')))) {
                continue;
            }
            $files[$id] = ['revision_id' => $revision->id] + $file;
        }
        return $files;
    }
}
