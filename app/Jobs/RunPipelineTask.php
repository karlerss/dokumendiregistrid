<?php

namespace App\Jobs;

use App\Application\Pipeline\Automation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class RunPipelineTask implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 3600;

    public function __construct(public int $taskId, public string $claim) {}

    public function handle(Automation $automation): void
    {
        $automation->run($this->taskId, $this->claim);
    }
}
