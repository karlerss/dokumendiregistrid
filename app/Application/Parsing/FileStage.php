<?php

namespace App\Application\Parsing;

use App\Application\Documents\Revisions;
use App\Models\DocumentRevision;
use App\Models\FileParseResult;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Shared input pinning, locking and private scratch files for parsing and OCR. */
final class FileStage
{
    public function __construct(private Revisions $revisions) {}

    /** @return array<int,FileParseResult> */
    public function run(DocumentRevision $revision, ?int $fileId, bool $force, string $stage,
        string $version, array $options, callable $process): array
    {
        $files = $revision->files;
        if ($fileId !== null) {
            if (!isset($files[$fileId])) {
                throw new InvalidArgumentException('Selected file is not part of this revision.');
            }
            $files = [$fileId => $files[$fileId]];
        }
        $results = [];
        foreach ($files as $id => $file) {
            $input = [
                'document_id' => $revision->document_id, 'revision_id' => $revision->id,
                'file_id' => $id, 'stage' => $stage, 'version' => $version, 'options' => $options,
            ];
            $key = Revisions::digest([$input, $revision->fingerprint]);
            $results[$id] = Cache::lock('file-stage:' . $key, 3700)->block(5,
                function () use ($force, $input, $key, $file, $process, $stage) {
                    $existing = $force ? null : FileParseResult::where('input_key', $key)->latest('id')->first();
                    if ($existing && $existing->status !== 'failed') {
                        return $existing;
                    }
                    $dir = storage_path('temp/private_' . Str::random(32));
                    $fs = new Filesystem();
                    try {
                        $fs->ensureDirectoryExists($dir, 0700);
                        $extension = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
                        $path = $dir . '/original.' . (preg_match('/^[a-z0-9]+$/', $extension) ? $extension : 'bin');
                        $bytes = $this->revisions->original($file);
                        if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                            throw new RuntimeException('Unable to stage original.');
                        }
                        unset($bytes);
                        $result = $process($path, $file, $existing);
                    } catch (Throwable $e) {
                        // Converter output and exception messages may contain private text.
                        $result = ['status' => 'failed', 'diagnostics' => ['error' => $e::class]];
                        if ($stage === 'parse' && $existing?->pages) {
                            // A storage outage while retrying native pages
                            // cannot invalidate the other pages already read.
                            $result['pages'] = $existing->pages;
                        }
                    } finally {
                        $fs->deleteDirectory($dir);
                    }
                    return FileParseResult::create($input + ['input_key' => $key] + $result + [
                        'parser' => $stage, 'pages' => [], 'signatures' => [], 'attachments' => [], 'diagnostics' => [],
                    ]);
                });
        }
        return $results;
    }
}
