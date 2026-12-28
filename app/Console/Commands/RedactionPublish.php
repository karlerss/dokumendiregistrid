<?php

namespace App\Console\Commands;

use App\Application\Pipeline\Workflow;
use App\Models\PiiRedaction;
use Illuminate\Console\Command;

final class RedactionPublish extends Command
{
    protected $signature = 'redaction:publish {redaction}';
    protected $description = 'Publish an authorized redaction after checking every candidate and verification';

    public function handle(Workflow $workflow): int
    {
        try {
            $row = PiiRedaction::findOrFail($this->argument('redaction'));
            $this->line("Redaction #{$row->id}, decision #{$row->decision_id}, revision #{$row->revision_id}");
            $workflow->run($row->revision, ['publish'], ['redaction' => $row->id]);
            $this->info('Published. File result '.$row->fresh()->files_status);
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Publication stopped ('.class_basename($e).'). Check authorization, candidate verification and storage operations.');
            return self::FAILURE;
        }
    }
}
