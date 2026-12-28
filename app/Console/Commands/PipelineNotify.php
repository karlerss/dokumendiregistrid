<?php

namespace App\Console\Commands;

use App\Application\Pipeline\Monitor;
use App\Mail\PipelineDigestMail;
use App\Models\PipelineTask;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class PipelineNotify extends Command
{
    protected $signature = 'pipeline:notify';

    protected $description = 'Send the administrator a digest of stalled tasks and work awaiting review';

    public function handle(Monitor $monitor): int
    {
        $to = config('mail.admin.address');
        if (! $to) {
            $this->warn('Pipeline digest disabled. ADMIN_EMAIL is unset.');

            return self::SUCCESS;
        }

        $lock = Cache::lock('pipeline:notify', 300);
        if (! $lock->get()) {
            return self::SUCCESS;
        }

        try {
            // Bound every digest and leave the remainder eligible for the next invocation.
            $tasks = $monitor->tasks('attention')->whereNull('notified_at')
                ->orderBy('id')->limit(50)->get(['id', 'document_id', 'status', 'kind']);
            if ($tasks->isEmpty()) {
                return self::SUCCESS;
            }

            $issues = $tasks->map(fn (PipelineTask $task) => [
                'id' => (int) $task->id,
                'document' => (int) $task->document_id,
                'kind' => Monitor::KINDS[$task->kind] ?? 'Muu töö',
                'reason' => Monitor::STATES[$task->status === 'review' ? 'review' : 'stalled'],
            ])->all();
            try {
                Mail::to($to)->send(new PipelineDigestMail($issues));
            } catch (Throwable) {
                // Transport errors can contain the message body or recipient.
                $this->error('Pipeline digest failed. Notifications remain pending.');

                return self::FAILURE;
            }

            foreach ($tasks->groupBy('status') as $status => $batch) {
                // A notification is not worker activity. Preserve updated_at and never
                // acknowledge a task that moved to another state during delivery.
                $monitor->tasks('attention')->where('status', $status)->whereNull('notified_at')
                    ->whereKey($batch->modelKeys())->toBase()->update(['notified_at' => now()]);
            }
            $this->info('Pipeline digest sent for '.count($issues).' tasks.');

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
