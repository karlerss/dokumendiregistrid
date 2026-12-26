<?php

namespace App\Application\Documents;

use Illuminate\Support\Facades\Cache;

/** All entry points use the same lock, including synchronous queue workers. */
final class DocumentLock
{
    private static array $held = [];

    public function run(int $documentId, callable $work): mixed
    {
        if (isset(self::$held[$documentId])) {
            return $work();
        }

        return Cache::lock("document-processing:$documentId", 3900)->block(10, function () use ($documentId, $work) {
            self::$held[$documentId] = true;
            try {
                return $work();
            } finally {
                unset(self::$held[$documentId]);
            }
        });
    }
}
