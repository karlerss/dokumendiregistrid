<?php

namespace App\Domain\Detection;

use App\Models\DocumentContent;
use App\Models\PiiDetectorRun;
use App\Models\PiiExtraction;

interface Detector
{
    /** @return array<int, array{subjects: array, document?: array, legal_entities?: array}> */
    public function handle(DocumentContent $content, PiiDetectorRun $run, ?PiiExtraction $pending): array;
}
