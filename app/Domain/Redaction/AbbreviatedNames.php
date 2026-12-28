<?php

namespace App\Domain\Redaction;

use App\Lib\Pii\Grounding;
use App\Models\PiiSubject;
use Illuminate\Support\Collection;

/** Alternate spellings of a two-part name already selected for redaction. */
final class AbbreviatedNames
{
    /**
     * A model can supply "Mari Kukk", "M. Kukk" and "Mari Kuke" but miss
     * "M. Kuke". Only reuse an attested abbreviation with surname spellings
     * verified for this same full given name. Never generate case endings.
     *
     * @param Collection<int, PiiSubject> $subjects
     * @param callable(string): bool $inSource exact match in a single source layer
     * @return list<string>
     */
    public static function matches(PiiSubject $subject, Collection $subjects, callable $inSource): array
    {
        $forms = array_map([Grounding::class, 'normalize'], $subject->verifiedForms());
        $name = Grounding::normalize((string)$subject->name);
        if (!in_array($name, $forms, true) || !preg_match('/^(\p{L}{2,}) (\p{L}{2,})$/u', $name, $parts)) {
            return [];
        }

        [, $given, $family] = $parts;
        $first = mb_substr($given, 0, 1);
        $prefix = $first.'. ';
        $short = [];
        foreach ($forms as $form) {
            if (str_starts_with($form, $given.' '.mb_substr($family, 0, 1))) {
                $surname = mb_substr($form, mb_strlen($given) + 1);
                if (preg_match('/^\p{L}{2,}$/u', $surname)) {
                    $short[$surname] = $prefix.$surname;
                }
            }
        }
        $missing = array_diff($short, $forms);
        $observed = array_intersect($short, $forms);
        if (!$missing || !$observed || !$inSource($name)) {
            return [];
        }

        // Replacements apply document-wide. A colleague sharing that
        // abbreviation makes attribution unsafe, even in a different file.
        $folded = array_map('mb_strtolower', array_keys($short));
        foreach ($subjects as $other) {
            if ($other->id === $subject->id) {
                continue;
            }
            foreach ([$other->name, ...$other->verifiedForms()] as $otherForm) {
                $words = explode(' ', mb_strtolower(Grounding::normalize((string)$otherForm)));
                if (mb_substr($words[0], 0, 1) === mb_strtolower($first) && in_array(end($words), $folded, true)) {
                    return [];
                }
            }
        }

        // General grounding also accepts substrings. For a new combination
        // require exact matches of both full names and both abbreviations.
        $attested = fn ($abbr, $surname) => $inSource($given.' '.$surname) && $inSource($abbr);
        if (!array_filter($observed, $attested, ARRAY_FILTER_USE_BOTH)) {
            return [];
        }
        return array_values(array_filter($missing, $attested, ARRAY_FILTER_USE_BOTH));
    }
}
