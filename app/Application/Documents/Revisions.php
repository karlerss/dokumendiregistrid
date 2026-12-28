<?php

namespace App\Application\Documents;

use App\Lib\Compliance\DecisionException;
use App\Models\Document;
use App\Models\DocumentContent;
use App\Models\DocumentDecision;
use App\Models\DocumentRevision;
use App\Models\File;
use App\Models\PipelineTask;
use App\Models\Signature;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Published columns are a projection. Never backfill from redacted display strings. */
final class Revisions
{
    private const COLUMNS = ['title', 'to', 'responsible', 'ai_title', 'ai_summary', 'type', 'reference', 'registration_date',
        'original_id', 'organisation_id', 'url', 'series', 'function', 'method', 'dossier', 'restriction'];

    public function __construct(private DocumentLock $lock) {}

    public function current(Document $document): DocumentRevision
    {
        return $this->lock->run($document->id, function () use ($document) {
            $doc = Document::with('files.signatures')->findOrFail($document->id);
            if ($doc->isRemoved()) {
                throw new DecisionException('Removed documents cannot be processed.');
            }
            $head = $this->head($doc->id);
            $publicHash = $this->publicHash($doc);
            if ($head && $head->public_hash === $publicHash) {
                return DocumentRevision::findOrFail($head->current_id);
            }
            if ($head && ($head->transition || $head->current_id !== $head->published_id)) {
                throw new DecisionException('Published files changed during staging. Review the revision before continuing.');
            }

            $active = $doc->activePiiRedaction();
            $before = $active?->before ?? [];
            $protected = $active || $doc->isRedacted();
            $review = $protected && !isset($before['document']['title']);
            $metadata = $doc->only(self::COLUMNS);
            $metadata['registration_date'] = $doc->getRawOriginal('registration_date');
            if ($protected) {
                $metadata = array_replace($metadata, array_intersect_key($before['document'] ?? [], $metadata));
                foreach (['title','to','responsible','ai_title','ai_summary'] as $key) {
                    $metadata[$key] = $before['document'][$key] ?? null;
                }
            }
            $files = [];
            foreach ($doc->files->sortBy('id') as $file) {
                $data = $file->only(['id','name','location','parent_id','contents','html','parsed_with','metadata','original_private_location']);
                $masked = $protected || $file->redacted_at || $file->original_withheld;
                if ($masked) {
                    $review = $review || !isset($before['files'][$file->id]['name']);
                    foreach (['name','contents','html'] as $key) {
                        $data[$key] = $before['files'][$file->id][$key] ?? null;
                    }
                }
                $data['signatures'] = [];
                foreach ($file->signatures->sortBy('id') as $sig) {
                    $fields = $sig->only(['id','file_id','name','pno','signing_time']);
                    if ($masked) {
                        $review = $review || !isset($before['signatures'][$sig->id]['name']);
                        foreach (['name','pno'] as $key) {
                            $fields[$key] = $before['signatures'][$sig->id][$key] ?? null;
                        }
                    }
                    $data['signatures'][$sig->id] = $fields;
                }
                try {
                    $bytes = Storage::disk(config($file->original_private_location ? 'pii.private_disk' : 'pii.public_disk'))
                        ->get($file->original_private_location ?: $file->location);
                } catch (\League\Flysystem\UnableToReadFile) {
                    $bytes = null;
                }
                $review = $review || !is_string($bytes);
                $data['hash'] = is_string($bytes) ? hash('sha256', $bytes) : null;
                $files[$file->id] = $data;
            }

            return DB::transaction(function () use ($doc, $metadata, $files, $review, $publicHash, $head) {
                $revision = $this->create($doc, $metadata, $files, false, $review);
                DB::table('document_heads')->updateOrInsert(['document_id' => $doc->id],
                    ['current_id' => $revision->id, 'published_id' => $revision->id, 'public_hash' => $publicHash]);
                if (!$head) {
                    foreach (['pii_extractions','pii_assessments','pii_redactions','review_items'] as $table) {
                        DB::table($table)->where('document_id', $doc->id)->whereNull('revision_id')->update(['revision_id' => $revision->id]);
                    }
                    $keep = $doc->reviewItems()->where('decision', 'keep')->latest('id')->first();
                    if ($keep) {
                        DocumentDecision::create([
                            'document_id' => $doc->id, 'revision_id' => $revision->id, 'review_item_id' => $keep->id,
                            'decision' => 'keep', 'actor' => $keep->decided_by ?? 'legacy', 'authority' => 'human',
                            'reason' => $keep->decision_reason ?? '', 'outcome' => 'published',
                        ]);
                    }
                }
                return $revision;
            });
        });
    }

    private function create(Document $doc, array $metadata, array $files, bool $staged, bool $review): DocumentRevision
    {
        // The last public projection still needs its URL checks during private staging.
        PipelineTask::where('document_id', $doc->id)->where('kind', '!=', 'exposure')
            ->whereIn('status', ['pending', 'retry', 'queued', 'review'])
            ->update(['status' => 'superseded', 'claim' => null]);

        return DocumentRevision::create([
            'document_id' => $doc->id, 'metadata' => $metadata, 'files' => $files,
            'fingerprint' => self::digest([$metadata, $files]), 'staged' => $staged, 'needs_review' => $review,
        ]);
    }

    public function stage(Document $doc, DocumentRevision $base, array $files, ?array $metadata = null): DocumentRevision
    {
        return DB::transaction(function () use ($doc, $base, $files, $metadata) {
            $this->assertIdle($doc->id);
            \App\Models\PiiRedaction::supersedePending($base->id);
            $revision = $this->create($doc, $metadata ?? $base->metadata, $files, true, $base->needs_review);
            if (!DB::table('document_heads')->where('document_id', $doc->id)->where('current_id', $base->id)
                ->update(['current_id' => $revision->id])) {
                throw new DecisionException('The source revision changed.');
            }
            return $revision;
        });
    }

    public function head(int $documentId): ?object
    {
        return DB::table('document_heads')->where('document_id', $documentId)->first();
    }

    public function assertIdle(int $documentId, ?string $resuming = null): void
    {
        $transition = $this->head($documentId)?->transition;
        if ($transition && $transition !== $resuming) {
            throw new DecisionException('An interrupted publication must finish first.');
        }
    }

    public function published(DocumentRevision $revision): void
    {
        $doc = Document::with('files.signatures')->findOrFail($revision->document_id);
        DB::table('document_heads')->where('document_id', $doc->id)->update([
            'published_id' => $revision->id, 'public_hash' => $this->publicHash($doc), 'transition' => null,
        ]);
    }

    private function publicHash(Document $document): string
    {
        return self::digest([$document->only(self::COLUMNS), $document->files->sortBy('id')->map(fn(File $file) => [
            $file->only(['id','location','parent_id','name','contents','html','parsed_with','metadata','original_withheld','original_private_location','redacted_location']),
            $file->signatures->sortBy('id')->map->only(['id','name','pno','signing_time'])->values(),
        ])->values()]);
    }

    public static function digest(mixed $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    /** Page-only staged PDFs have no aggregate text. Use only the inventory pinned by the decision. */
    public static function textFiles(DocumentRevision $revision, ?int $contentId): array
    {
        $files = $revision->files;
        if (!$revision->staged || !$contentId) {
            return $files;
        }

        $content = DocumentContent::where('revision_id', $revision->id)->findOrFail($contentId);
        $coverage = $content->coverage;
        $surfaces = $content->surfaces;
        $pages = [];
        foreach ($content->sources as $key => ['file_id' => $id, 'page' => $page]) {
            if ($id < 0 && $page !== null && $key === "page:$id:$page" && ($coverage[$key] ?? null) === 'ok') {
                $pages[$id][$page] = $surfaces[$key];
            }
        }
        foreach ($pages as $id => $values) {
            $file = $files[$id] ?? null;
            if ($file && empty($file['detached']) && $file['contents'] === null && $file['html'] === null
                && strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) === 'pdf'
                && ($coverage["body:$id"] ?? null) === 'ok' && !isset($coverage["native:$id"])) {
                ksort($values, SORT_NUMERIC);
                $files[$id]['contents'] = implode("\n\n", $values);
            }
        }
        return $files;
    }

    /** Resolve immutable content independently of where an original lives now. */
    public function original(array $file): string
    {
        $key = $this->privateLocation($file);
        $bytes = Storage::disk(config($key ? 'pii.private_disk' : 'pii.public_disk'))->get($key ?: $file['location']);
        if (!is_string($bytes) || !isset($file['hash']) || hash('sha256', $bytes) !== $file['hash']) {
            throw new DecisionException('Missing or changed original for file #'.$file['id'].'.');
        }
        return $bytes;
    }

    private function privateLocation(array $file): ?string
    {
        if ($file['original_private_location']) {
            return $file['original_private_location'];
        }
        $key = File::whereKey($file['id'])->where('location', $file['location'])->value('original_private_location');
        if (!$key && DB::table('publication_operations')->where('location', $file['location'])->where('operation', 'copy')
            ->where('status', 'done')->exists() && Storage::disk(config('pii.private_disk'))->exists($file['location'])) {
            $key = $file['location'];
        }
        return $key;
    }

    public function snapshot(DocumentRevision $revision): Document
    {
        $document = new Document();
        $document->setRawAttributes(['id' => $revision->document_id] + $revision->metadata, true);
        $files = new Collection();
        foreach ($revision->files as $attributes) {
            $file = new File();
            $attributes['original_private_location'] = $this->privateLocation($attributes);
            $file->setRawAttributes(['document_id' => $revision->document_id] + array_diff_key($attributes, ['signatures'=>true]), true);
            $file->setRelation('signatures', new Collection(array_map(fn($s) => new Signature($s), array_values($attributes['signatures']))));
            $files->push($file);
        }
        return $document->setRelation('files', $files);
    }
}
