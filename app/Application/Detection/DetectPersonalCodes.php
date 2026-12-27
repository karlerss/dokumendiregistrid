<?php

namespace App\Application\Detection;

use App\Domain\Detection\Detector;
use App\Lib\Pii\PersonalCode;
use App\Models\DocumentContent;
use App\Models\PiiDetectorRun;
use App\Models\PiiExtraction;

final class DetectPersonalCodes implements Detector
{
    public const VERSION = 1;

    public function handle(DocumentContent $content, PiiDetectorRun $run, ?PiiExtraction $pending): array
    {
        $subjects = [];
        foreach ($content->surfaces as $text) {
            // The common printed form groups the first seven digits and the
            // last four. Preserve every spelling for later exact replacement.
            preg_match_all('/(?<!\d)[1-8]\d{6}\h*\d{4}(?!\d)/u', $text, $matches);
            foreach (array_unique($matches[0]) as $form) {
                $code = PersonalCode::normalize($form);
                if (!PersonalCode::isValid($code)) {
                    continue;
                }
                $subjects[$code] ??= [
                    'name' => null, 'personal_code' => $form, 'role' => 'MENTIONED',
                    'surface_forms' => [], 'confidence' => 'LOW',
                ];
                if (!in_array($form, $subjects[$code]['surface_forms'], true)) {
                    $subjects[$code]['surface_forms'][] = $form;
                }
            }
        }
        return [['subjects' => array_values($subjects)]];
    }
}
