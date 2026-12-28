<?php

namespace App\Application\Detection;

use App\Domain\Detection\Detector;
use App\Models\DocumentContent;
use App\Models\PiiDetectorRun;
use App\Models\PiiExtraction;

final class DetectContacts implements Detector
{
    public const VERSION = 1;

    private const PATTERNS = [
        'EMAIL' => '/[\pL\pN._%+-]+@[\pL\pN.-]+\.[\pL]{2,}/u',
        'PHONE' => '/(?<![\d+])(?:\+372[\h-]?|(?:telefon|tel|mob)\.?\h*:?\h*\K)[3-7](?:[\h-]?\d){6,7}(?!\d)/iu',
    ];

    public function handle(DocumentContent $content, PiiDetectorRun $run, ?PiiExtraction $pending): array
    {
        $subjects = [];
        foreach ($content->surfaces as $text) {
            foreach (self::PATTERNS as $type => $pattern) {
                preg_match_all($pattern, $text, $matches);
                foreach ($matches[0] as $value) {
                    $subjects[$value] = [
                        'name' => null, 'confidence' => 'LOW',
                        'identifiers' => [['type' => $type, 'value' => $value, 'nature' => 'UNKNOWN']],
                    ];
                }
            }
        }
        return [['subjects' => array_values($subjects)]];
    }
}
