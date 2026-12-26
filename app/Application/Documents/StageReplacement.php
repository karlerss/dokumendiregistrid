<?php

namespace App\Application\Documents;

use App\Application\Parsing\ParseFile;
use App\Application\Parsing\PersistTree;
use App\Lib\Compliance\DecisionException;
use App\Lib\Compliance\ReviewQueue;
use App\Lib\Fetcher\AdrFetcher;
use App\Models\Document;
use App\Models\DocumentRevision;
use App\Models\File;
use App\Models\ReviewItem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

final class StageReplacement
{
    public function __construct(private Revisions $revisions, private DocumentLock $lock, private PersistTree $trees) {}

    /** @return list<File> Private snapshots. No new public file rows exist yet. */
    public function replace(File $file, string $path): array
    {
        $tree = app(ParseFile::class)->tree($path);
        $doc = $file->document;
        return $this->lock->run($doc->id, function () use ($doc, $file, $tree) {
            $base = $this->revisions->current($doc);
            if (!isset($base->files[$file->id])) {
                throw new DecisionException('This file has already been replaced.');
            }
            $files = $base->files;
            $removed = [$file->id => true];
            do {
                $count = count($removed);
                foreach ($files as $id => $entry) {
                    if (isset($removed[$entry['parent_id']])) {
                        $removed[$id] = true;
                    }
                }
            } while (count($removed) !== $count);
            // The original container still embeds the replaced child. It cannot represent the new tree.
            for ($parent = $file->parent_id; $parent !== null; $parent = $files[$parent]['parent_id']) {
                if (!isset($files[$parent]) || isset($removed[$parent])) {
                    throw new DecisionException('Inconsistent parent chain.');
                }
                $files[$parent]['detached'] = true;
            }
            $new = $this->trees->stage($tree, $file->parent_id);
            $revision = $this->save($doc, $base, $new, array_diff_key($files, $removed));
            return $this->revisions->snapshot($revision)->files->whereIn('id', array_keys($new))->values()->all();
        });
    }

    public function refetch(Document $doc, bool $metadataOnly = false, bool $unhideAfterReview = false): DocumentRevision
    {
        return $this->lock->run($doc->id, function () use ($doc, $metadataOnly, $unhideAfterReview) {
            $base = $this->revisions->current($doc);
            $fetcher = new AdrFetcher($doc->organisation);
            [$data, $links] = $fetcher->getPageData($doc->url);
            if ($metadataOnly) {
                [$props, $restrictions] = $fetcher->getDocPropsFromData($doc->original_id, $data);
                return $this->save($doc, $base, [], $base->files, ['restrictions' => $restrictions, 'unhide_after_review' => false] + $props + $base->metadata);
            }
            if ($unhideAfterReview && ($data['Juurdepääsupiirang'] ?? null) !== 'Avalik') {
                throw new DecisionException('The refetched registry page does not confirm public access.');
            }
            $trees = $fetcher->downloadTrees($doc->original_id, $links);
            if (count($trees) !== count($links) || (!$trees && $base->files)) {
                throw new DecisionException('Incomplete refetch. No files replaced.');
            }
            return $this->save($doc, $base, $this->trees->stage($trees), [],
                ['unhide_after_review' => $unhideAfterReview] + $base->metadata);
        });
    }

    private function save(Document $doc, DocumentRevision $base, array $new, array $retained, ?array $metadata = null): DocumentRevision
    {
        try {
            $metadata ??= ['unhide_after_review' => false] + $base->metadata;
            $metadata['ai_title'] = $metadata['ai_summary'] = null;
            $revision = DB::transaction(function () use ($doc, $base, $retained, $new, $metadata) {
                $revision = $this->revisions->stage($doc, $base, $retained + $new, $metadata);
                $item = app(ReviewQueue::class)->flag($doc, null, ReviewItem::SOURCE_ADMIN, ReviewItem::PRIORITY_NAMED,
                    "revision #{$revision->id}", 'Uus versioon ootab läbivaatamist.', ['revision_id' => $revision->id]);
                $item->update(['revision_id' => $revision->id]);
                return $revision;
            });
        } catch (\Throwable $e) {
            Storage::disk(config('pii.private_disk'))->delete(array_column($new, 'original_private_location'));
            throw $e;
        }

        // Docling and PDFBox return aggregate text. Inspect pages independently,
        // outside the write transaction, without starting a second OCR pass.
        // On interruption the persisted revision remains private and incomplete.
        foreach ($revision->files as $id => $file) {
            $extension = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
            if (in_array($extension, ['pdf', ...File::IMAGE_EXTENSIONS], true)) {
                app(ParseFile::class)->run($revision, $id);
            }
        }
        return $revision;
    }
}
