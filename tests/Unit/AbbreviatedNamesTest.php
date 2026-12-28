<?php

namespace Tests\Unit;

use App\Domain\Redaction\AbbreviatedNames;
use App\Domain\Redaction\SurfaceMatcher;
use App\Models\PiiSubject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AbbreviatedNamesTest extends TestCase
{
    private const FORMS = ['Mari Kukk', 'Mari Kuke', 'M. Kukk'];
    private const TEXT = 'Mari Kukk, Mari Kuke, M. Kukk, M. Kuke';

    public static function evidence(): array
    {
        return [
            'all four forms in one source' => [self::FORMS, [self::TEXT], null, ['M. Kuke']],
            'no model abbreviation' => [['Mari Kukk', 'Mari Kuke'], [self::TEXT]],
            'no model inflection' => [['Mari Kukk', 'M. Kukk'], [self::TEXT]],
            'already supplied' => [[...self::FORMS, 'M. Kuke'], [self::TEXT]],
            'no full name in source' => [self::FORMS, ['Mari Kuke, M. Kukk, M. Kuke']],
            'longer surname' => [self::FORMS, [self::TEXT.'saar']],
            'partial abbreviation' => [self::FORMS, ['Mari Kukk, Mari Kuke, M. Kukk-Saar, M. Kuke']],
            'partial full name' => [self::FORMS, ['Mari Kukk, Mari Kukesaar, M. Kukk, M. Kuke']],
            'different layers' => [self::FORMS, ['Mari Kukk, Mari Kuke, M. Kukk, M.', 'Kuke']],
            'shared initial and surname' => [self::FORMS, [self::TEXT], 'MART KUKK'],
            'another owner' => [self::FORMS, [self::TEXT], 'M. Kuke'],
            'different surname' => [['Mari Kukk', 'Mari Rõõm', 'M. Kukk'], [self::TEXT.', Mari Rõõm, M. Rõõm']],
        ];
    }

    #[DataProvider('evidence')]
    public function test_combines_only_corroborated_spellings(array $forms, array $sources, ?string $other = null, array $expected = []): void
    {
        $subject = new PiiSubject(['id' => 1, 'name' => 'Mari Kukk',
            'surface_forms' => array_map(fn ($s) => ['text' => $s], $forms)]);
        $subjects = collect([$subject]);
        if ($other !== null) {
            $subjects->push(new PiiSubject(['id' => 2, 'name' => $other]));
        }
        $this->assertSame($expected, AbbreviatedNames::matches($subject, $subjects,
            fn ($s) => collect($sources)->contains(fn ($text) => SurfaceMatcher::count($text, $s, 'exact_name') > 0)));
    }
}
