<?php

namespace App\Application\Publication;

use App\Application\Documents\Revisions;
use App\Domain\Documents\ObjectStore;
use App\Lib\CdnPurge;
use Illuminate\Support\Facades\DB;

/** Persist the intent before each object operation. Retries reuse its destination. */
final class StorageJournal
{
    public function __construct(private ObjectStore $objects, private CdnPurge $cdn) {}

    public function write(int $doc, ?int $redaction, string $transition, string $kind, string $key, string $bytes): void
    {
        $this->perform($doc, $redaction, $transition, $kind, $key,
            fn() => $this->objects->write($key, $bytes, $kind === 'copy'));
    }

    public function withdraw(int $doc, ?int $redaction, string $transition, string $key): void
    {
        $this->perform($doc, $redaction, $transition, 'delete', $key, fn() => $this->objects->delete($key, false));
        $this->perform($doc, $redaction, $transition, 'purge', $key, fn() => $this->purge($key));
    }

    public function discard(int $doc, ?int $redaction, string $transition, string $key): void
    {
        $this->perform($doc, $redaction, $transition, 'discard', $key, fn() => $this->objects->delete($key, true));
    }

    private function perform(int $doc, ?int $redaction, string $transition, string $kind, string $key, callable $work): void
    {
        $hash = Revisions::digest([$doc, $transition, $kind, $key]);
        DB::table('publication_operations')->insertOrIgnore([
            'document_id' => $doc, 'redaction_id' => $redaction, 'operation' => $kind, 'location' => $key,
            'operation_key' => $hash, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $op = DB::table('publication_operations')->where('operation_key', $hash)->first();
        if ($op->status !== 'done') {
            $this->attempt($op, $work);
        }
    }

    private function purge(string $key): void
    {
        $result = $this->cdn->keys([$key]);
        if ($result['failed'] || $result['skipped']) {
            throw new \RuntimeException('CDN purge pending.');
        }
    }

    public function retryPurge(object $operation): void
    {
        $this->attempt($operation, fn() => $this->purge($operation->location));
    }

    private function attempt(object $operation, callable $work): void
    {
        $row = DB::table('publication_operations')->where('id', $operation->id);
        $row->increment('attempts', 1, ['updated_at' => now(), 'status' => 'pending']);
        try {
            $work();
            $row->update(['status' => 'done', 'error' => null, 'updated_at' => now()]);
        } catch (\Throwable $e) {
            $row->update(['status' => 'failed', 'error' => $e::class, 'updated_at' => now()]);
            // Losing the purge must not roll back an already completed withdrawal.
            if ($operation->operation !== 'purge') {
                throw new \RuntimeException('Storage transition requires retry.', previous: $e);
            }
        }
    }
}
