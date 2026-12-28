<?php

namespace App\Console\Commands;

use App\Application\Pipeline\Automation;
use App\Application\Publication\PublishRedaction;
use App\Application\Publication\StorageJournal;
use App\Jobs\RevertRedaction;
use App\Lib\CdnPurge;
use App\Models\DocumentDecision;
use App\Models\PiiRedaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Reconcile pending work after queue timeouts or failed CDN requests. */
final class RecoverPublications extends Command
{
    protected $signature = 'pipeline:recover {--limit=20}';
    protected $description = 'Retry outstanding CDN purges and recover stale KEEP and restoration requests';

    public function handle(StorageJournal $journal, CdnPurge $cdn, PublishRedaction $publisher): int
    {
        $limit = max(1, (int)$this->option('limit'));
        $before = now()->subMinutes(max(1, (int)config('pii.requeue_after_minutes')));
        $failed = 0;
        if ($cdn->configured()) {
            $operations = DB::table('publication_operations')->where('operation', 'purge')->where('status', '!=', 'done')
                ->orderBy('updated_at')->orderBy('id')->limit($limit)->get();
            foreach ($operations as $operation) {
                $journal->retryPurge($operation);
                if (DB::table('publication_operations')->where('id', $operation->id)->value('status') !== 'done') {
                    $failed++;
                }
            }
        }
        foreach (DocumentDecision::where('decision', 'keep')->whereNull('superseded_at')
            ->where('outcome', 'requested')->where('updated_at', '<', $before)->oldest('updated_at')->limit($limit)->get() as $decision) {
            try {
                $publisher->keep($decision);
            } catch (\Throwable $e) {
                $decision->touch();
                app(Automation::class)->escalate($decision->document_id, $decision->revision_id, 'publication',
                    "keep:$decision->id", 'interrupted');
                $this->error("Decision #{$decision->id} requires follow-up (".class_basename($e).').');
                $failed++;
            }
        }
        foreach (PiiRedaction::where('text_status', 'applied')->whereNull('reverted_at')
            ->where('revert_requested_at', '<', $before)->oldest('revert_requested_at')->limit($limit)->get() as $row) {
            $row->update(['revert_requested_at' => now()]);
            RevertRedaction::dispatch($row->id, $row->revert_requested_by)->afterCommit();
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
