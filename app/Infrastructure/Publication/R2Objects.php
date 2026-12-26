<?php

namespace App\Infrastructure\Publication;

use App\Domain\Documents\ObjectStore;
use Illuminate\Support\Facades\Storage;

final class R2Objects implements ObjectStore
{
    public function write(string $key, string $bytes, bool $private): void
    {
        $disk = Storage::disk(config($private ? 'pii.private_disk' : 'pii.public_disk'));
        if (!$disk->put($key, $bytes) || $disk->get($key) !== $bytes) {
            throw new \RuntimeException('Storage copy did not verify.');
        }
    }

    public function delete(string $key, bool $private): void
    {
        $disk = Storage::disk(config($private ? 'pii.private_disk' : 'pii.public_disk'));
        if (!$disk->delete($key) || $disk->exists($key)) {
            throw new \RuntimeException('Storage deletion did not verify.');
        }
    }
}
