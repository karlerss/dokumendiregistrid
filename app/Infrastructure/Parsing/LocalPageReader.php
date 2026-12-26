<?php

namespace App\Infrastructure\Parsing;

use App\Domain\Parsing\PageReader;
use Illuminate\Support\Facades\Process;
use RuntimeException;

final class LocalPageReader implements PageReader
{
    public function read(string $path, array $pages = [], array $languages = []): array
    {
        $process = Process::timeout(600)->run([
            config('pii.python'), __DIR__ . '/read_pages.py', $path,
            json_encode($pages, JSON_THROW_ON_ERROR), implode('+', $languages),
        ]);
        if (!$process->successful()) {
            throw new RuntimeException('Page extraction failed.');
        }
        $result = json_decode($process->output(), true, flags: JSON_THROW_ON_ERROR);
        $count = $result['count'] ?? 0;
        if ($count < 1 || array_keys($result['pages'] ?? []) !== ($pages ?: range(1, $count))) {
            throw new RuntimeException('Incomplete page result.');
        }
        return $result;
    }
}
