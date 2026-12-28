<?php

namespace App\Console\Commands;

use App\Application\Pipeline\Workflow;
use App\Models\PiiRedaction;
use Illuminate\Console\Command;

class RedactionGenerate extends Command
{
    protected $signature = 'redaction:generate {redaction} {--file=} {--text} {--force}';

    protected $description = 'Generate private candidates for an authorized redaction, optionally for only one file or the text';

    public function handle(Workflow $workflow): int
    {
        $file = $this->option('file');
        if ($file !== null && ($this->option('text') || !preg_match('/^-?[1-9]\d*$/D', $file))) {
            $this->error('Provide either --text or --file with an attachment ID.');
            return self::INVALID;
        }
        $row = PiiRedaction::find($this->argument('redaction'));
        if (!$row || !$row->revision_id || !$row->decision_id) {
            $this->error('An authorized redaction with a revision is required.');
            return self::FAILURE;
        }
        $stage = $this->getName() === 'redaction:verify' ? 'verify' : 'generate';
        $this->line("Redaction #{$row->id}, decision #{$row->decision_id}, revision #{$row->revision_id}");
        try {
            $result = $workflow->run($row->revision, [$stage], [
                'redaction' => $row->id, 'text' => (bool)$this->option('text'),
                'file' => $file !== null ? (int)$file : null, 'force' => (bool)$this->option('force'),
            ]);
            $kind = $stage === 'verify' ? 'verification' : 'candidate';
            foreach ($result[$stage]['ids'] as $id => $output) {
                $label = $id === 'text' ? 'Text' : "File #$id";
                $this->line("$label, $kind #$output");
            }
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error("$stage failed (".class_basename($e).'). Check the active decision, inputs and pipeline:status.');
            return self::FAILURE;
        }
    }
}
