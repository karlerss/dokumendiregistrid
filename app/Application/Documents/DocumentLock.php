<?php

namespace App\Application\Documents;

use Illuminate\Support\Facades\Cache;

/** All entry points use the same lock, including synchronous queue workers. */
final class DocumentLock
{
    private static array $held = [];

    /** A non-blocking caller gets false if a different process holds the lock. */
    public function run(int $documentId, callable $work, bool $wait = true): mixed
    {
        if (isset(self::$held[$documentId])) {
            return $work();
        }

        $lock = Cache::lock("document-processing:$documentId", 3900);
        $callback = function () use ($documentId, $work) {
            self::$held[$documentId] = true;
            try {
                return $work();
            } finally {
                unset(self::$held[$documentId]);
            }
        };
        return $wait ? $lock->block(10, $callback) : $lock->get($callback);
    }
}
