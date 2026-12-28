<?php

namespace App\Application\Publication;

use App\Lib\Compliance\ExposureChecker;
use App\Models\Document;

/** Read-only. A follow-up report never authorizes storage mutations. */
final class VerifyExposure
{
    public function __construct(private ExposureChecker $checker) {}

    public function run(Document $document): array
    {
        return $this->checker->document($document->fresh() ?? throw new \RuntimeException('Document unavailable.'));
    }
}
