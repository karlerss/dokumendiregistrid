<?php

namespace App\Application\Publication;

use App\Application\Documents\Revisions;
use App\Application\Pipeline\Automation;
use App\Infrastructure\Redaction\PrivateCandidates;
use App\Lib\Compliance\DecisionException;
use App\Lib\Pii\RedactionPlanner as Plan;
use App\Models\Document;
use App\Models\DocumentRevision;
use App\Models\DocumentStatusChange;
use App\Models\File;
use App\Models\PipelineTask;
use App\Models\PiiRedaction;
use App\Models\RedactionFile;
use App\Models\Signature;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Project a verified snapshot into the compatibility fields, object links and search index. */
final class Publication
{
    public function __construct(private Revisions $revisions, private StorageJournal $journal, private PrivateCandidates $candidates) {}

    /** @param array<int,RedactionFile|null> $results Explicit verification failure is represented by null. */
    public function project(DocumentRevision $revision, string $transition, array $text, array $results,
        ?PiiRedaction $row, callable $commit, bool $restore = false): void
    {
        $doc = Document::with('files.signatures')->findOrFail($revision->document_id);
        $this->revisions->assertIdle($doc->id, $transition);
        $live = $doc->files->keyBy('id');
        $plan = $restore ? [] : ($row?->plan['files'] ?? []);
        $links = [];
        $oldKeys = [];
        $originals = [];
        $redactionId = $row?->id;

        // Validate ALL originals before the first storage mutation. This also covers KEEP.
        foreach ($revision->files as $id => $file) {
            $this->revisions->original($file);
            $withhold = !empty($file['detached']) || (isset($plan[$id]) && $plan[$id]['action'] !== Plan::ACTION_KEEP);
            $links[$id] = [
                'original_withheld' => $withhold, 'redacted_location' => null,
                'original_private_location' => $withhold ? ($file['original_private_location'] ?: $file['location']) : null,
                'redacted_at' => $plan ? now() : null,
            ];
        }
        foreach ($live as $id => $file) {
            if ($file->redacted_location) {
                $oldKeys[] = $file->redacted_location;
            }
            // Older interrupted jobs set original_withheld before moving the object.
            if ((!$file->original_withheld || !$file->original_private_location)
                && (!isset($links[$id]) || $links[$id]['original_withheld'])) {
                $originals[$id] = $file->location;
            }
        }

        DB::table('document_heads')->where('document_id', $doc->id)->update(['transition' => $transition]);

        // A replaced original must remain available for private historical analysis.
        $published = DocumentRevision::findOrFail($this->revisions->head($doc->id)->published_id);
        foreach ($originals as $id => $key) {
            $original = $published->files[$id] ?? throw new DecisionException('Incomplete publication snapshot.');
            $this->journal->write($doc->id, $redactionId, $transition, 'copy', $key, $this->revisions->original($original));
            $oldKeys[] = $key;
        }

        foreach ($revision->files as $id => $file) {
            $candidate = $results[$id] ?? null;
            if ($candidate?->candidate_location) {
                $links[$id]['redacted_location'] = $this->promote($candidate, $doc->id, $transition, $text['files'][$id]['name']);
            } elseif (!$links[$id]['original_withheld'] && (!isset($live[$id]) || $live[$id]->original_withheld)) {
                $this->journal->write($doc->id, $redactionId, $transition, $restore ? 'restore' : 'promote',
                    $file['location'], $this->revisions->original($file));
            }
        }
        $obsolete = array_diff(array_unique($oldKeys), array_column($links, 'redacted_location'));
        foreach ($obsolete as $key) {
            $this->journal->withdraw($doc->id, $redactionId, $transition, $key);
        }

        DB::transaction(function () use ($doc, $revision, $links, $text, $live, $plan, $commit, $published, $restore, $row, $transition) {
            // A recheck release applies once. A later restriction or a retry must not unhide a page.
            if (!$restore && $published->id !== $revision->id && !empty($revision->metadata['unhide_after_review'])
                && (!$row || $row->decision?->authority === 'human')
                && DocumentStatusChange::where('document_id', $doc->id)->latest('id')->value('to_status') === 'public') {
                $doc->visible = true;
            }
            $old = $live->keys()->diff(array_keys($links));
            Signature::whereIn('file_id', $old)->delete();
            File::whereIn('id', $old)->delete();
            foreach ($revision->files as $id => $file) {
                $target = $live->get($id) ?? new File(['id' => $id, 'document_id' => $doc->id]);
                $target->forceFill($links[$id] + $text['files'][$id] + Arr::only($file, ['location','parent_id','parsed_with','metadata']))->save();
                foreach ($file['signatures'] as $sid => $signature) {
                    Signature::updateOrCreate(['id' => $sid, 'file_id' => $id], $text['signatures'][$sid] + ['signing_time' => $signature['signing_time']]);
                }
            }
            $doc->forceFill($text['document'] + ['redacted_at' => $plan ? now() : null] +
                Arr::only($revision->metadata, ['registration_date','restriction']))->save();
            if (isset($revision->metadata['restrictions'])) {
                $doc->restrictions()->delete();
                foreach ($revision->metadata['restrictions'] as $basis) {
                    $doc->restrictions()->create(['basis' => $basis]);
                }
            }
            $doc->ftsIndexSingle();
            $commit();
            $this->revisions->published($revision);
            PipelineTask::where('document_id', $doc->id)->where('revision_id', $revision->id)
                ->where('kind', 'publication')->where('status', 'review')->update(['status' => 'done']);
            app(Automation::class)->schedule($doc->id, $revision->id, 'exposure', $transition, $restore ? null : $row?->id);
        }, 3);
    }

    /** Publish only this recovered attachment. Other private candidates remain private. */
    public function recoverFile(PiiRedaction $row, File $file, RedactionFile $candidate, callable $commit): void
    {
        $revision = $row->revision;
        $transition = "file:{$row->id}:{$file->id}:{$candidate->id}";
        $this->revisions->assertIdle($row->document_id, $transition);
        $this->revisions->original($revision->files[$file->id]);
        DB::table('document_heads')->where('document_id', $row->document_id)->update(['transition' => $transition]);
        $destination = $this->promote($candidate, $row->document_id, $transition, $file->name);

        DB::transaction(function () use ($row, $file, $candidate, $destination, $revision, $transition, $commit) {
            $file->update(['redacted_location' => $destination]);
            $candidate->update(['publication_status' => 'published']);
            $commit();
            $this->revisions->published($revision);
            app(Automation::class)->schedule($row->document_id, $revision->id, 'exposure', $transition, $row->id);
        }, 3);
    }

    private function promote(RedactionFile $candidate, int $documentId, string $transition, string $name): string
    {
        if (!$candidate->public_location) {
            $base = pathinfo(basename($name), PATHINFO_FILENAME) ?: 'file';
            $ext = $candidate->action === Plan::ACTION_REWRITE_TEXT ? 'txt' : 'pdf';
            $candidate->update(['public_location' => Str::random(32).'/'.$base.'.'.$ext]);
        }
        $this->journal->write($documentId, $candidate->redaction_id, $transition, 'promote', $candidate->public_location, $this->candidates->read($candidate));

        return $candidate->public_location;
    }

    public static function originalText(DocumentRevision $revision, ?int $contentId): array
    {
        $text = ['document' => Arr::only($revision->metadata, ['title','to','responsible','ai_title','ai_summary',
            'type','reference','series','function','method','dossier']), 'files' => [], 'signatures' => []];
        foreach (Revisions::textFiles($revision, $contentId) as $id => $file) {
            $text['files'][$id] = Arr::only($file, ['name','contents','html']);
            foreach ($file['signatures'] as $sid => $signature) {
                $text['signatures'][$sid] = Arr::only($signature, ['name','pno']);
            }
        }
        return $text;
    }
}
