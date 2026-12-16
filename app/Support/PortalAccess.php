<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use RuntimeException;

final class PortalAccess
{
    // Nginx checks this same marker for the Worker. Missing means closed,
    // including on a fresh production installation or after a storage failure.
    public function __construct(private readonly ?string $marker = null)
    {
    }

    private function path(): string
    {
        return $this->marker ?? storage_path('app/portal-open');
    }

    public function isOpen(): bool
    {
        clearstatcache(true, $this->path());
        return is_file($this->path());
    }

    public function setOpen(bool $open): void
    {
        $path = $this->path();
        if ($open) {
            touch($path);
        } elseif (is_file($path)) {
            unlink($path);
        }

        if ($this->isOpen() !== $open) {
            throw new RuntimeException('Could not update public access');
        }

        Log::notice('Portal public access changed', ['open' => $open]);
    }
}
