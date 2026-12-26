<?php

namespace App\Jobs;

use App\Lib\Compliance\BatchRedaction;
use App\Models\ComplianceAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The /haldus/isikuandmed "redact all" buttons (by band, or the filtered
 * list): runs the batch decision on the queue (planning reads originals from
 * storage, too slow for a web request). Each document gets its own decision
 * and RedactDocument job.
 */
class RedactBandsBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 3600;

    // Jobs queued before named accounts were introduced have no actor field.
    public string $actor = BatchRedaction::ACTOR;

    /**
     * @param string[] $bands
     * @param int[]|null $documentIds the filtered list instead of whole bands
     */
    public function __construct(
        public array $bands,
        public string $reason,
        public ?string $reference = null,
        public ?array $documentIds = null,
        string $actor = BatchRedaction::ACTOR,
    )
    {
        $this->actor = $actor;
    }

    public function handle(BatchRedaction $batch): void
    {
        $result = $this->documentIds !== null
            ? $batch->runForDocuments($this->documentIds, $this->reason, $this->reference, apply: true, actor: $this->actor)
            : $batch->run($this->bands, $this->reason, $this->reference, apply: true, actor: $this->actor);

        ComplianceAction::create([
            'effect' => 'batch_redaction_completed',
            'actor' => $this->actor,
            'result' => ['bands' => $this->bands, 'reason' => $this->reason, 'reference' => $this->reference]
                + ($this->documentIds !== null ? ['documents' => count($this->documentIds)] : []) + $result['counts'],
        ]);
    }
}
