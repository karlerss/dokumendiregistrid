<?php

namespace App\Jobs;

use App\Lib\Pii\Redactor;
use App\Models\PiiRedaction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RedactDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 1800;

    public function __construct(public int $redactionId)
    {
    }

    public function handle(Redactor $redactor): void
    {
        $redaction = PiiRedaction::find($this->redactionId);
        if (!$redaction || $redaction->isReverted()) {
            return;
        }
        $redactor->execute($redaction);
    }
}
