<?php

namespace App\Application\Redaction;

use App\Application\Documents\Revisions;
use App\Domain\Redaction\SurfaceMatcher;
use App\Lib\Pii\Grounding;
use App\Models\PiiRedaction;
use App\Models\RedactionFile;

/** Generate the compatibility fields privately, without touching live FTS. */
final class RedactText
{
    public function __construct(private Candidates $candidates) {}

    public function run(PiiRedaction $redaction, bool $force = false): RedactionFile
    {
        return $this->candidates->generate($redaction, null, $force, function () use ($redaction) {
            $plan = $redaction->plan;
            $replace = fn(?string $value) => SurfaceMatcher::replaceAll($value, $plan['replacements']);
            $text = ['document' => [], 'files' => [], 'signatures' => []];
            $revision = $redaction->revision;
            foreach (['title', 'to', 'responsible', 'ai_title', 'ai_summary', 'type', 'reference', 'series', 'function', 'method', 'dossier'] as $field) {
                $text['document'][$field] = str_starts_with($field, 'ai_') && !empty($plan['clear_ai_summary'])
                    ? null : $replace($revision->metadata[$field] ?? null);
            }
            foreach (Revisions::textFiles($revision, $plan['content_id']) as $id => $file) {
                $contents = $replace($file['contents']);
                $html = $replace($file['html']);
                // Test block boundaries and joined inline elements separately.
                if (SurfaceMatcher::containsHtml($html, $plan['replacements'])) {
                    $html = self::htmlFromText($contents ?? $replace(Grounding::stripHtml($file['html'])));
                }
                $text['files'][$id] = ['name' => $replace($file['name']), 'contents' => $contents, 'html' => $html];
                foreach ($file['signatures'] as $sid => $signature) {
                    $text['signatures'][$sid] = ['name' => $replace($signature['name']), 'pno' => $replace($signature['pno'])];
                }
            }

            return [null, [], $text];
        });
    }

    public static function htmlFromText(?string $text): string
    {
        $paras = preg_split('/\n\s*\n/', trim((string)$text)) ?: [];
        return implode("\n", array_map(fn($p) => '<p>'.nl2br(e(trim($p))).'</p>', array_filter($paras, fn($p) => trim($p) !== '')));
    }
}
