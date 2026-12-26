<?php

namespace App\Application\Redaction;

use App\Application\Documents\Revisions;
use App\Domain\Redaction\SurfaceMatcher;
use App\Infrastructure\Redaction\PrivateCandidates;
use App\Lib\Pii\MessageRenderer;
use App\Lib\Pii\PdfRedactor;
use App\Lib\Pii\RedactionPlanner as Plan;
use App\Lib\Pii\SpreadsheetRedactor;
use App\Models\PiiRedaction;
use App\Models\RedactionFile;

final class RedactFile
{
    public function __construct(
        private Candidates $candidates,
        private PrivateCandidates $storage,
        private Revisions $revisions,
        private PdfRedactor $pdf,
        private MessageRenderer $messages,
        private SpreadsheetRedactor $sheets,
    ) {}

    public function run(PiiRedaction $redaction, int $fileId, bool $force = false, ?int $retryTaskId = null): RedactionFile
    {
        return $this->candidates->generate($redaction, $fileId, $force, function (string $action) use ($redaction, $fileId) {
            if (in_array($action, [Plan::ACTION_KEEP, Plan::ACTION_WITHHOLD], true)) {
                return [null, [], null];
            }

            $replacements = $redaction->plan['replacements'];
            $source = $redaction->revision->files[$fileId];
            $bytes = $this->revisions->original($source);
            if ($action === Plan::ACTION_REWRITE_TEXT) {
                return [SurfaceMatcher::replaceAll($bytes, $replacements), [], null];
            }

            $file = $this->revisions->snapshot($redaction->revision)->files->findOrFail($fileId);

            return $this->storage->inWorkspace(function (string $dir) use ($file, $action, $bytes, $replacements) {
                $extra = [];
                if ($action === Plan::ACTION_RENDER_AND_REDACT) {
                    $src = $dir.'/rendered.pdf';
                    $this->messages->toPdf($this->messages->render($file, $replacements, $bytes), $src);
                } elseif (in_array($action, [Plan::ACTION_REDACT_PDF, Plan::ACTION_CONVERT_AND_REDACT], true)) {
                    $ext = $file->getExtension();
                    $src = $dir.'/source.'.$ext;
                    if (file_put_contents($src, $bytes) !== strlen($bytes)) {
                        throw new \RuntimeException('Could not write original');
                    }
                    if ($action === Plan::ACTION_CONVERT_AND_REDACT) {
                        if ($ext === 'xls') {
                            $src = $this->pdf->convertTo($src, $dir, 'xlsx');
                            $ext = 'xlsx';
                        }
                        // Clipping and number formatting hide values in a printed sheet.
                        if (in_array($ext, SpreadsheetRedactor::FORMATS, true)) {
                            $extra['cells'] = $this->sheets->redact($src, $ext, $replacements);
                        }
                        $src = $this->pdf->convertToPdf($src, $dir);
                    }
                } else {
                    throw new \RuntimeException('Unknown file action');
                }

                $out = $dir.'/candidate.pdf';
                $result = $this->pdf->redact($src, $out, $replacements);
                $candidate = file_get_contents($out);
                if (!is_string($candidate) || $candidate === '') {
                    throw new \RuntimeException('Empty PDF candidate');
                }

                return [$candidate, $result + $extra, null];
            });
        }, $retryTaskId);
    }
}
