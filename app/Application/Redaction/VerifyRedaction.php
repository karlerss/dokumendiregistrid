<?php

namespace App\Application\Redaction;

use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Domain\Redaction\SurfaceMatcher;
use App\Infrastructure\Redaction\PrivateCandidates;
use App\Lib\Pii\Grounding;
use App\Lib\Pii\PdfRedactor;
use App\Lib\Pii\RedactionPlanner as Plan;
use App\Models\PiiRedaction;
use App\Models\RedactionFile;
use App\Models\RedactionVerification;

final class VerifyRedaction
{
    public const VERSION = '1';

    public function __construct(
        private Candidates $candidates,
        private PrivateCandidates $storage,
        private DocumentLock $lock,
        private PdfRedactor $pdf,
        private Revisions $revisions,
    ) {}

    public function run(PiiRedaction $redaction, ?int $fileId = null, bool $force = false): RedactionVerification
    {
        return $this->lock->run($redaction->document_id, function () use ($redaction, $fileId, $force) {
            $this->revisions->assertIdle($redaction->document_id);
            $candidate = $this->candidates->current($redaction, $fileId) ?? throw new \RuntimeException('Generate this candidate first');
            $checks = [];
            $reason = 'candidate_missing_or_changed';
            try {
                $bytes = $this->storage->read($candidate);
                if (!$force && ($cached = $this->report($candidate))?->passed) {
                    return $cached;
                }
                $checks['integrity'] = true;
                $replacements = $redaction->plan['replacements'];
                switch ($candidate->action) {
                    case 'TEXT':
                        $reason = 'unsafe_text';
                        $this->checkText($candidate->text, $replacements);
                        $checks['text'] = true;
                        break;
                    case Plan::ACTION_KEEP:
                    case Plan::ACTION_WITHHOLD:
                        $checks['action'] = $candidate->action;
                        break;
                    case Plan::ACTION_REWRITE_TEXT:
                        $reason = 'unsafe_rewrite';
                        $source = $this->revisions->original($redaction->revision->files[$fileId]);
                        if (SurfaceMatcher::contains($bytes, $replacements) || $bytes !== SurfaceMatcher::replaceAll($source, $replacements)) {
                            throw new \RuntimeException('Invalid text rewrite');
                        }
                        $checks['rewrite'] = true;
                        break;
                    default:
                        $reason = 'pdf_verification_failed';
                        $details = $candidate->details;
                        $this->storage->inWorkspace(function (string $dir) use ($bytes, $replacements, $details) {
                            $path = $dir.'/candidate.pdf';
                            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                                throw new \RuntimeException('Cannot write candidate');
                            }
                            $this->pdf->verify($path, $replacements, $details['evidence']);
                        });
                        $checks += ['pages' => $details['pages'], 'embedded_text' => true, 'ocr' => true, 'pixels' => true];
                        if ($candidate->action === Plan::ACTION_REDACT_PDF) {
                            $reason = 'missing_expected_occurrences';
                            $this->checkHits($redaction, $fileId, $details['hits']);
                            $checks['expected_occurrences'] = true;
                        }
                }
                $reason = null;
            } catch (\Throwable) {
                // Raw converter errors can contain private text and file names.
                $checks['failed'] = $reason;
            }

            return $candidate->verifications()->create([
                'candidate_hash' => $candidate->candidate_hash, 'verifier_version' => self::VERSION,
                'passed' => $reason === null, 'checks' => $checks, 'reason' => $reason,
            ]);
        });
    }

    /** Publication cannot silently select an older candidate or a previous pass. */
    public function verified(PiiRedaction $redaction, ?int $fileId = null): RedactionFile
    {
        $candidate = $this->candidates->current($redaction, $fileId);
        if (!$candidate || !$this->report($candidate)?->passed) {
            throw new \RuntimeException('A current verified candidate is required');
        }
        $this->storage->read($candidate);

        return $candidate;
    }

    public function failed(PiiRedaction $redaction, int $fileId): bool
    {
        $candidate = $this->candidates->current($redaction, $fileId);
        return $candidate && $this->report($candidate)?->passed === false;
    }

    private function report(RedactionFile $candidate): ?RedactionVerification
    {
        $report = $candidate->verifications()->latest('id')->first();
        return $report && $report->verifier_version === self::VERSION && $candidate->candidate_hash === $report->candidate_hash
            ? $report : null;
    }

    private function checkText(array $text, array $replacements): void
    {
        foreach ([$text['document'], ...array_values($text['files']), ...array_values($text['signatures'])] as $fields) {
            foreach ($fields as $key => $value) {
                $unsafe = in_array($key, ['html', 'ai_summary'], true)
                    ? SurfaceMatcher::containsHtml($value, $replacements)
                    : SurfaceMatcher::contains($value, $replacements);
                if ($unsafe) {
                    throw new \RuntimeException('Planned form survived redaction');
                }
            }
        }
    }

    /** A second OCR pass can miss the same text twice. Require source counts too. */
    private function checkHits(PiiRedaction $row, int $fileId, array $hits): void
    {
        $file = $row->revision->files[$fileId];
        $planned = $row->plan['files'][$fileId]['expected'] ?? [];
        foreach ($row->plan['replacements'] as $r) {
            $form = $r['surface'];
            $kind = $r['kind'] ?? 'identifier';
            $expected = max(
                $planned[$form] ?? 0,
                SurfaceMatcher::count($file['contents'], $form, $kind),
                SurfaceMatcher::count(Grounding::stripHtml($file['html']), $form, $kind),
                SurfaceMatcher::count(html_entity_decode(strip_tags((string)$file['html']), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $form, $kind),
            );
            if (!is_int($hits[$form] ?? null) || $hits[$form] < $expected) {
                throw new \RuntimeException('Fewer PDF matches than expected');
            }
        }
    }
}
