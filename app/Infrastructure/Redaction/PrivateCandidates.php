<?php

namespace App\Infrastructure\Redaction;

use App\Models\RedactionFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Private object keys contain no file names or other source text. */
final class PrivateCandidates
{
    public function store(RedactionFile $candidate, string $bytes): void
    {
        // Persist the key first so interrupted writes can be erased on removal.
        $key = 'candidates/'.$candidate->id.'/'.Str::random(32);
        $candidate->update(['candidate_location' => $key]);
        if (!Storage::disk(config('pii.private_disk'))->put($key, $bytes)) {
            throw new \RuntimeException('Candidate write failed');
        }
    }

    public function read(RedactionFile $candidate): string
    {
        if ($candidate->status !== 'generated') {
            throw new \RuntimeException('Generation incomplete');
        }
        if ($candidate->candidate_location !== null) {
            $bytes = Storage::disk(config('pii.private_disk'))->get($candidate->candidate_location);
        } else {
            // KEEP and WITHHOLD are explicit, content-free actions.
            $bytes = json_encode($candidate->text ?? $candidate->action, JSON_THROW_ON_ERROR);
        }
        if (!is_string($bytes) || !hash_equals((string)$candidate->candidate_hash, hash('sha256', $bytes))) {
            throw new \RuntimeException('Missing or changed candidate');
        }
        return $bytes;
    }

    /** All adapter inputs, intermediates and exports stay outside the web root. */
    public function inWorkspace(callable $work): mixed
    {
        $dir = storage_path('temp/pii_'.Str::random(24));
        if (!mkdir($dir, 0700, true)) {
            throw new \RuntimeException('Failed to allocate private workspace');
        }
        try {
            return $work($dir);
        } finally {
            app('files')->deleteDirectory($dir);
        }
    }
}
