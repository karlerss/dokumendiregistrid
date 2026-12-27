<?php

namespace App\Application\Documents;

use App\Application\Parsing\ParseInventory;
use App\Models\Document;
use App\Models\DocumentRevision;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/** Private, unpublished files for the development review portal. */
final class ReviewOriginals
{
    private function pending(Document $document): ?DocumentRevision
    {
        if (!app()->environment('local') || config('pii.review_originals') !== true
            || config('filesystems.disks.'.config('pii.private_disk').'.driver') !== 'local'
            || $document->isRemoved()) {
            return null;
        }

        // Reading the review copy must never create a revision or fetch public storage.
        return DocumentRevision::query()
            ->join('document_heads as h', 'h.current_id', '=', 'document_revisions.id')
            ->where('h.document_id', $document->id)
            ->where('document_revisions.document_id', $document->id)
            ->whereColumn('h.current_id', '!=', 'h.published_id')
            ->whereNull('h.transition')->where('staged', true)
            ->first(['document_revisions.*']);
    }

    /** @return array<int, array> Staged file IDs are negative and scoped to one revision. */
    private function entries(DocumentRevision $revision): array
    {

        $files = [];
        foreach ($revision->files as $id => $file) {
            $key = $file['original_private_location'] ?? '';
            if (!is_int($id) || $id >= 0 || ($file['id'] ?? null) !== $id || !empty($file['detached'])
                || !str_starts_with($key, 'originals/') || !Str::isUuid(substr($key, strlen('originals/')))) {
                continue;
            }
            $files[$id] = $file;
        }
        return $files;
    }

    public function find(Document $document, string $revisionId, string $fileId): ?array
    {
        $revision = $this->pending($document);
        if (!$revision || (string)$revision->id !== $revisionId) {
            return null;
        }
        return $this->entries($revision)[$fileId] ?? null;
    }

    /** Build the regular viewer's file tree in memory, without changing the public relation. */
    public function forViewer(Document $document): ?Collection
    {
        $revision = $this->pending($document);
        if (!$revision || !($entries = $this->entries($revision))) {
            return null;
        }

        $parsed = app(ParseInventory::class)->latest($revision);
        $files = app(Revisions::class)->snapshot($revision)->files
            ->filter(fn($file) => isset($entries[$file->id]));
        foreach ($files as $file) {
            $file->revision_id = $revision->id;
            if (!isset($entries[$file->parent_id])) {
                $file->parent_id = null;
            }
            $result = $parsed[$file->id] ?? [];
            $pages = implode("\n\n", array_column($result['pages'] ?? [], 'text'));
            $file->contents = trim($pages) !== '' ? $pages : ($result['contents'] ?? $file->contents);
            // Keep the text tab local and escaped, including for mail and Office attachments.
            $file->html = null;
        }
        $children = $files->groupBy('parent_id');
        foreach ($files as $file) {
            $file->setRelation('children', $children->get($file->id, new Collection()));
        }
        return $files;
    }
}
