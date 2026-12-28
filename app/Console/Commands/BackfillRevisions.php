<?php

namespace App\Console\Commands;

use App\Application\Documents\Revisions;
use App\Models\Document;
use Illuminate\Console\Command;

final class BackfillRevisions extends Command
{
    protected $signature = 'documents:backfill-revisions {document?} {--limit=100}';
    protected $description = 'Snapshot existing originals and flag uncertain provenance without changing public columns';

    public function handle(Revisions $revisions): int
    {
        $docs = Document::whereNull('removed_at')->orderBy('id')
            ->when($this->argument('document'), fn($q, $id) => $q->whereKey($id),
                fn($q) => $q->whereNotIn('id', fn($sub) => $sub->select('document_id')->from('document_heads')))
            ->limit(max(1, (int)$this->option('limit')))->pluck('id');
        $failed = 0;
        foreach ($docs as $id) {
            try {
                $revision = $revisions->current(Document::findOrFail($id));
                $this->line("Document #$id revision #{$revision->id}".($revision->needs_review ? ' needs review' : ''));
            } catch (\Throwable $e) {
                $this->error("Document #$id failed (".class_basename($e).').');
                $failed++;
            }
        }
        return $failed || (!$docs->count() && $this->argument('document')) ? self::FAILURE : self::SUCCESS;
    }
}
