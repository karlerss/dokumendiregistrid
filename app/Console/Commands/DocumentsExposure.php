<?php

namespace App\Console\Commands;

use App\Application\Publication\VerifyExposure;
use App\Models\Document;
use Illuminate\Console\Command;

class DocumentsExposure extends Command
{
    protected $signature = 'documents:exposure {document}';

    protected $description = 'Probe the document page and current and retired public keys, including withheld originals';

    public function handle(VerifyExposure $verify): int
    {
        $document = Document::find($this->argument('document'));
        if (!$document) {
            $this->error('Document unavailable.');
            return self::FAILURE;
        }
        $this->line("Document #{$document->id}");
        $report = $verify->run($document);
        $rows = [];
        foreach ([$report['page'], ...$report['objects']] as $i => $entry) {
            // Object names can contain the very strings that were removed.
            $label = $i === 0 ? 'Page' : 'Key '.substr(hash('sha256', $entry['key']), 0, 12);
            $pending = array_column($entry['outstanding_operations'] ?? [], 'operation');
            $rows[] = [$label, $entry['http'] ?? 'unknown', $entry['outcome'], implode(', ', $pending)];
        }
        $this->table(['Source', 'HTTP', 'Outcome', 'Outstanding operations'], $rows);
        if ($report['follow_up']) {
            $this->warn('Exposure requires follow-up.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
