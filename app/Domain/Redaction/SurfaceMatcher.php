<?php

namespace App\Domain\Redaction;

/**
 * Match the NFC surface with Unicode spacing, letter/digit boundaries and
 * Estonian name endings. The same contract is tested against the PDF worker
 * with tests/__fixtures/redaction-matches.json.
 */
final class SurfaceMatcher
{
    private static function canonical(string $value): string
    {
        $text = \Normalizer::normalize($value, \Normalizer::FORM_C);
        if ($text === false) {
            throw new \RuntimeException('Invalid Unicode in redaction input');
        }
        return $text;
    }

    private static function normalize(string $surface): string
    {
        $needle = trim(preg_replace('/[\s\x{200B}\x{FEFF}]+/u', ' ', self::canonical($surface)));
        if ($needle === '') {
            throw new \InvalidArgumentException('Cannot match an empty redaction surface');
        }
        return $needle;
    }

    public static function count(?string $text, string $surface, string $kind = 'identifier'): int
    {
        $matches = preg_match_all(self::pattern($surface, $kind), self::canonical((string)$text));
        if ($matches === false) {
            throw new \RuntimeException('Could not verify redaction matches');
        }
        return $matches;
    }

    public static function replaceAll(?string $text, array $replacements): ?string
    {
        if ($text === null || $text === '' || $replacements === []) {
            return $text;
        }
        $text = self::canonical($text);
        foreach ($replacements as $r) {
            $pattern = self::pattern($r['surface'], $r['kind'] ?? 'identifier');
            $text = preg_replace_callback($pattern, static fn() => $r['replacement'], $text);
            if ($text === null) {
                throw new \RuntimeException('Could not apply redaction matches');
            }
        }
        return $text;
    }

    /** Preserve paragraph/cell boundaries, join words split by inline tags. */
    public static function htmlText(?string $html): string
    {
        $spaced = preg_replace(
            '#</?(?:article|aside|address|br|caption|dd|div|dl|dt|footer|form|h[1-6]|head|header|hr|li|main|nav|ol|p|pre|section|table|td|th|tr|ul)\b[^>]*>#i',
            ' ',
            (string)$html,
        );

        return html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function containsHtml(?string $html, array $replacements): bool
    {
        if (!$html) {
            return false;
        }
        if (self::contains(self::htmlText($html), $replacements)) {
            return true;
        }
        foreach ([$html, strip_tags($html), preg_replace('/<[^>]*>/u', ' ', $html)] as $view) {
            if (self::contains(html_entity_decode($view, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $replacements)) {
                return true;
            }
        }
        return false;
    }

    public static function contains(?string $text, array $replacements): bool
    {
        foreach ($replacements as $r) {
            if ($r['surface'] !== $r['replacement'] && self::count($text, $r['surface'], $r['kind'] ?? 'identifier') > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Regex for a surface form: whitespace-tolerant, and bounded only where
     * the form itself would otherwise run into more of the same: a form
     * starting or ending with a letter may not continue into a letter, one
     * starting or ending with a digit may not continue into a digit, and
     * punctuation needs no boundary. Text extracted from PDFs often glues
     * fields together ("48208160244Tagastamise", "Paul2,1"), so a code may
     * touch a word and a name may touch a number.
     *
     * Name forms that are multi-word or reasonably long also swallow a
     * trailing run of lowercase letters, so Estonian case endings ("Mari
     * Maasikase", "Maasikasele") are covered without being listed. Short
     * single-word forms stay strict so "Tamm" cannot eat "Tammsaare".
     *
     * E-mail addresses take in the rest of their local part (the extraction
     * may have caught only its end) and have no right boundary: the domain
     * is often glued to the next word ("…@gmail.comei saada").
     */
    public static function pattern(string $surface, string $kind = 'identifier'): string
    {
        $normalized = self::normalize($surface);
        $parts = preg_split('/\s+/u', $normalized);
        $quoted = implode('[\s\x{200B}\x{FEFF}]+', array_map(fn($p) => preg_quote($p, '/'), $parts));

        if (preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/u', $normalized)) {
            return '/(?<![\p{L}\p{N}._%+-])[\p{L}\p{N}._%+-]*' . $quoted . '/u';
        }

        if ($kind === 'exact_name') {
            // A confirmed abbreviation must never expand into a different name.
            $word = "[\\p{L}\\p{N}\\p{M}\\p{Pd}'’]";
            return '/(?<!'.$word.')'.$quoted.'(?!'.$word.')/u';
        }

        $left = self::boundary(mb_substr($normalized, 0, 1), behind: true);
        $tolerant = $kind === 'name' && (count($parts) > 1 || mb_strlen($normalized) >= 6) && !preg_match('/\.$/u', $normalized);
        $right = $tolerant && preg_match('/\p{L}$/u', $normalized)
            ? '\p{Ll}*(?!\p{L})'
            : self::boundary(mb_substr($normalized, -1), behind: false);

        return '/' . $left . $quoted . $right . '/u';
    }

    /** Lookaround that stops a form from continuing into the same kind of character. */
    private static function boundary(string $char, bool $behind): string
    {
        $class = match (true) {
            (bool)preg_match('/\p{L}/u', $char) => '\p{L}',
            (bool)preg_match('/\p{N}/u', $char) => '\p{N}',
            default => null,
        };
        if ($class === null) {
            return '';
        }
        return $behind ? "(?<!$class)" : "(?!$class)";
    }
}
