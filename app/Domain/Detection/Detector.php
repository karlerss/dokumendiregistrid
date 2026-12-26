<?php

namespace App\Domain\Detection;

use App\Models\DocumentContent;
use App\Models\PiiDetectorRun;

interface Detector
{
    /** @return array<int, array{subjects: array, document?: array, legal_entities?: array}> */
    public function handle(DocumentContent $content, PiiDetectorRun $run, string $actor): array;
}
