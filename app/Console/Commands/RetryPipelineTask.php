<?php

namespace App\Console\Commands;

use App\Models\ComplianceAction;
use App\Models\PipelineTask;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class RetryPipelineTask extends Command
{
    protected $signature = 'pipeline:retry {task : Task ID from the pipeline monitor}';
    protected $description = 'Retry an unresolved check after fixing its cause, subject to all original authorization checks';

    public function handle(): int
    {
        $id = (string) $this->argument('task');
        $queued = ctype_digit($id) && DB::transaction(function () use ($id) {
            $task = PipelineTask::where('status', 'review')->whereIn('kind', ['coverage', 'assessment', 'file', 'exposure'])
                ->find($id);
            if (!$task || !PipelineTask::whereKey($task->id)->where('status', 'review')->update([
                'status' => 'pending', 'attempts' => 0, 'claim' => null, 'available_at' => now(),
                'error' => null, 'notified_at' => null,
            ])) {
                return false;
            }
            ComplianceAction::create([
                'document_id' => $task->document_id, 'effect' => 'pipeline_retry_requested', 'actor' => 'artisan',
                'result' => ['task_id' => $task->id, 'previous_attempts' => $task->attempts],
            ]);
            return true;
        }, 3);
        if (!$queued) {
            $this->error('Select a coverage, assessment, file or exposure task awaiting review.');
            return self::FAILURE;
        }
        $this->info("Task #$id will run on the next pipeline:coordinate pass.");
        return self::SUCCESS;
    }
}
