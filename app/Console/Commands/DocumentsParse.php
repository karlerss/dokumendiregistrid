<?php

namespace App\Console\Commands;

use App\Application\Documents\Revisions;
use App\Application\Pipeline\Workflow;
use App\Models\Document;
use App\Models\DocumentRevision;
use App\Models\FileParseResult;
use Illuminate\Console\Command;
use Throwable;

class DocumentsParse extends Command
{
    protected $signature = 'documents:parse {document} {--revision=} {--file=} {--force}';

    protected $description = 'Parse stored originals privately without refetching or updating public files';

    public function handle(Revisions $revisions): int
    {
        $stage = $this->getName() === 'documents:ocr' ? 'ocr' : 'parse';
        $file = $this->option('file');
        $pages = $stage === 'ocr' ? $this->option('pages') : null;
        if (($file !== null && !preg_match('/^-?[1-9]\d*$/D', $file))
            || ($pages !== null && ($file === null || !preg_match('/^[1-9]\d*(,[1-9]\d*)*$/D', $pages)))) {
            $this->error('Specify a file ID and comma-separated positive page numbers.');
            return self::INVALID;
        }
        try {
            $doc = Document::whereNull('removed_at')->findOrFail($this->argument('document'));
            $revision = $this->option('revision') === null
                ? $revisions->current($doc)
                : DocumentRevision::where('document_id', $doc->id)->findOrFail($this->option('revision'));
            $ids = $file === null ? array_keys($revision->files) : [(int)$file];
            if (array_diff($ids, array_keys($revision->files))) {
                $this->error('Selected file does not belong to this revision.');
                return self::INVALID;
            }
            $this->line("Document #{$doc->id}, revision #{$revision->id}, files " . implode(', ', $ids));
            $options = [
                'file' => $file !== null ? (int)$file : null,
                'pages' => $pages !== null ? array_map('intval', explode(',', $pages)) : [],
                'force' => (bool)$this->option('force'),
            ];
            $results = app(Workflow::class)->run($revision, [$stage], $options);
            foreach (FileParseResult::findMany($results[$stage]) as $result) {
                $this->line("File #{$result->file_id}, result #{$result->id}, {$result->status}");
            }
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error("Cannot complete private {$stage} (" . class_basename($e) . ').');
            return self::FAILURE;
        }
    }
}
