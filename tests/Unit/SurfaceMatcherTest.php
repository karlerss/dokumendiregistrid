<?php

namespace Tests\Unit;

use App\Domain\Redaction\SurfaceMatcher;
use PHPUnit\Framework\TestCase;

class SurfaceMatcherTest extends TestCase
{
    public function test_shared_match_corpus(): void
    {
        $corpus = json_decode(file_get_contents(__DIR__.'/../__fixtures/redaction-matches.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($corpus as $case) {
            [$surface, $kind, $text, $expected] = $case;
            $replacements = [compact('surface', 'kind') + ['replacement' => '[X]']];
            if (isset($case[4])) {
                $text = trim(SurfaceMatcher::htmlText($text));
            }

            $this->assertSame($expected, SurfaceMatcher::replaceAll($text, $replacements));
            $this->assertSame(substr_count($expected, '[X]'), SurfaceMatcher::count($text, $surface, $kind));
        }
    }
}
