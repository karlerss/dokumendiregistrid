<?php

namespace App\Jobs;

use App\Lib\Compliance\BatchRedaction;
use App\Lib\Compliance\FailedRedactionRemoval;
use App\Models\ComplianceAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The /haldus/isikuandmed "remove failed redactions" button: removing deletes
 * every stored copy and purges the CDN, too slow for a web request.
 */
class RemoveFailedRedactions implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 3600;

    // Jobs queued before named accounts were introduced have no actor field.
    public string $actor = BatchRedaction::ACTOR;

    // A serialized job from before selection pinning has no authority to remove anything.
    public ?array $selection = null;

    public function __construct(
        public string $reason,
        public ?string $reference = null,
        string $actor = BatchRedaction::ACTOR,
        ?array $selection = null,
    )
    {
        $this->actor = $actor;
        $this->selection = $selection;
    }

    public function handle(FailedRedactionRemoval $removal): void
    {
        if (!$this->selection) {
            ComplianceAction::create([
                'effect' => 'batch_removal_skipped', 'actor' => $this->actor,
                'result' => ['error' => 'Missing pinned selection'],
            ]);
            return;
        }
        $result = $removal->run($this->selection, $this->reason, $this->reference, $this->actor);

        ComplianceAction::create([
            'effect' => 'batch_removal_completed',
            'actor' => $this->actor,
            'result' => ['reason' => $this->reason, 'reference' => $this->reference] + $result,
        ]);
    }
}
