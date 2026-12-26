<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PipelineStatus extends Command
{
    protected $signature = 'pipeline:status {document} {--run= : Select a run instead of the latest one}';

    protected $description = 'Inspect pinned inputs, stage attempts and result IDs without printing document text';

    public function handle(): int
    {
        $run = DB::table('pipeline_runs')->where('document_id', $this->argument('document'))
            ->when($this->option('run') !== null, fn ($query) => $query->where('id', $this->option('run')))
            ->latest('id')->first();
        if (!$run) {
            $this->error('No matching pipeline run.');
            return self::FAILURE;
        }
        $this->line("Run #{$run->id}, document #{$run->document_id}, revision #{$run->revision_id}, {$run->status}");
        $inputs = json_decode($run->inputs, true, flags: JSON_THROW_ON_ERROR);
        $this->line(implode(' -> ', $inputs['stages']));
        $steps = DB::table('pipeline_steps')->where('run_id', $run->id)->orderBy('id')->get();
        $this->table(['Attempt', 'Stage', 'Status', 'ms', 'Tokens', 'Result IDs / error type'],
            $steps->map(fn ($step) => [
                $step->id, $step->stage, $step->status, $step->duration_ms, $step->tokens,
                $step->error ?? $step->outputs,
            ]));
        return self::SUCCESS;
    }
}
