<?php

namespace App\Lib\Pii;

use App\Models\Document;
use App\Models\File;
use App\Models\PiiRedaction;
use App\Models\Signature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Executes a redaction plan (pii_plan.md §6) in two steps:
 *
 *  - text: every stored string the site shows (file text, HTML, file names,
 *    title, addressee, responsible, signatures, AI summary) and the FTS
 *    index, in one transaction, verified afterwards; public links to files
 *    with a non-KEEP action are switched off at once.
 *  - files: the originals, per the plan's file actions: true PDF redaction,
 *    office→PDF conversion + redaction, text rewrite, or withholding. The
 *    original always ends up in the private bucket.
 *
 * Every prior value is stored on the redaction row so revert() can undo it.
 */
class Redactor
{
    public function __construct(private PdfRedactor $pdf, private MessageRenderer $messages, private SpreadsheetRedactor $sheets)
    {
    }

    // ----------------------------------------------------------------- text

    public function applyText(PiiRedaction $redaction): bool
    {
        $document = $redaction->document()->with(['files.signatures'])->first();
        if (!$document) {
            $redaction->text_status = PiiRedaction::STATUS_FAILED;
            $redaction->appendLog('text', 'failed', ['error' => 'document deleted']);
            $redaction->save();
            return false;
        }

        $plan = $redaction->plan;
        $replacements = $plan['replacements'] ?? [];
        $fileActions = $plan['files'] ?? [];
        $staleCopies = [];

        try {
            DB::transaction(function () use ($document, $redaction, $plan, $replacements, $fileActions, &$staleCopies) {
                // Taking over from the redaction in effect (RedactionPlanner::supersede).
                $previous = !empty($plan['supersedes']) ? PiiRedaction::find($plan['supersedes']) : null;
                if ($previous?->isInProgress()) {
                    throw new \RuntimeException("redaction #{$previous->id} is still running");
                }
                if ($previous?->isReverted()) {
                    $previous = null; // the document is back to its original: nothing to take over
                }

                $before = ['document' => [], 'files' => [], 'signatures' => []];

                foreach (['title', 'to', 'responsible', 'ai_title', 'ai_summary', 'file_contents', 'redacted_at'] as $col) {
                    $before['document'][$col] = $document->getRawOriginal($col);
                }
                $document->title = RedactionPlanner::replaceAll($document->title, $replacements);
                $document->to = RedactionPlanner::replaceAll($document->to, $replacements);
                $document->responsible = RedactionPlanner::replaceAll($document->responsible, $replacements);
                if (!empty($plan['clear_ai_summary'])) {
                    $document->ai_title = null;
                    $document->ai_summary = null;
                }
                $document->redacted_at = now();

                foreach ($document->files as $file) {
                    /** @var File $file */
                    $before['files'][$file->id] = [
                        'name' => $file->name, 'contents' => $file->contents, 'html' => $file->html,
                        'original_withheld' => (bool)$file->original_withheld, 'redacted_at' => $file->redacted_at?->toIso8601String(),
                    ];
                    $file->name = RedactionPlanner::replaceAll($file->name, $replacements);
                    $file->contents = RedactionPlanner::replaceAll($file->contents, $replacements);
                    $file->html = $this->redactHtml($file->html, $file->contents, $replacements);
                    $action = $fileActions[(string)$file->id]['action'] ?? RedactionPlanner::ACTION_KEEP;
                    if ($action !== RedactionPlanner::ACTION_KEEP) {
                        // Link off immediately; the file step fills redacted_location later.
                        $file->original_withheld = true;
                        // An earlier redacted copy still shows what this plan adds.
                        if ($file->redacted_location) {
                            $staleCopies[] = $file->redacted_location;
                            $file->redacted_location = null;
                        }
                    }
                    $file->redacted_at = now();
                    $file->save();

                    foreach ($file->signatures as $sig) {
                        /** @var Signature $sig */
                        $before['signatures'][$sig->id] = ['name' => $sig->name, 'pno' => $sig->pno];
                        $sig->name = RedactionPlanner::replaceAll($sig->name, $replacements);
                        $sig->pno = RedactionPlanner::replaceAll($sig->pno, $replacements);
                        $sig->save();
                    }
                }

                $document->save();
                $document->ftsIndexSingle();
                $document->touch();

                // Verify on a fresh read: none of the removed strings may remain.
                $fresh = Document::query()->with('files.signatures')->findOrFail($document->id);
                $grounding = Grounding::forDocument($fresh);
                $leftover = [];
                $labels = array_map(fn($r) => $r['replacement'], $replacements);
                foreach ($replacements as $r) {
                    if (in_array($r['surface'], $labels, true)) {
                        continue; // a form that equals a label (e.g. initials in metadata)
                    }
                    $in = $grounding->find($r['surface']);
                    if ($in) {
                        $leftover[] = ['surface' => $r['surface'], 'in' => $in];
                    }
                }
                if ($leftover) {
                    throw new LeftoverException($leftover);
                }

                if ($previous) {
                    // Revert goes back to the original, not to the earlier redaction.
                    $prior = $previous->before ?? [];
                    $before['document'] = array_merge($before['document'], $prior['document'] ?? []);
                    foreach (['files', 'signatures'] as $kind) {
                        $before[$kind] = array_replace($before[$kind], array_intersect_key($prior[$kind] ?? [], $before[$kind]));
                    }
                    $previous->reverted_at = now();
                    $previous->reverted_by = $redaction->applied_by;
                    $previous->appendLog('superseded', 'applied', ['by_redaction' => $redaction->id]);
                    $previous->save();
                    $redaction->appendLog('supersede', 'applied', ['redaction_id' => $previous->id]);
                }

                $redaction->before = $before;
                $redaction->text_status = PiiRedaction::STATUS_APPLIED;
                $redaction->applied_at = now();
                $redaction->appendLog('text', 'applied', ['replacements' => count($replacements)]);
                $redaction->save();
            });
        } catch (LeftoverException $e) {
            $redaction->text_status = PiiRedaction::STATUS_FAILED;
            $redaction->files_status = PiiRedaction::STATUS_SKIPPED;
            $redaction->appendLog('text', 'failed', ['leftover' => $e->leftover]);
            $redaction->save();
            return false;
        } catch (\Throwable $e) {
            $redaction->text_status = PiiRedaction::STATUS_FAILED;
            $redaction->files_status = PiiRedaction::STATUS_SKIPPED;
            $redaction->appendLog('text', 'failed', ['error' => mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 1000)]);
            $redaction->save();
            return false;
        }

        if ($staleCopies) {
            try {
                Storage::disk(config('pii.public_disk'))->delete($staleCopies);
                app(\App\Lib\CdnPurge::class)->keys($staleCopies);
            } catch (\Throwable $e) {
                // Unlinked already; the object only lingers in the bucket.
                $redaction->appendLog('text', 'stale_copy_delete_failed', ['keys' => $staleCopies, 'error' => mb_substr($e->getMessage(), 0, 500)]);
                $redaction->save();
            }
        }
        return true;
    }

    /**
     * Replace inside the HTML; if a removed form still shows in the stripped
     * text (PDFBox splits words across tags), regenerate the HTML from the
     * already-redacted plain text instead.
     */
    private function redactHtml(?string $html, ?string $redactedContents, array $replacements): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }
        $out = RedactionPlanner::replaceAll($html, $replacements);
        $g = new Grounding(['h' => Grounding::stripHtml($out)]);
        foreach ($replacements as $r) {
            if ($g->occurs($r['surface'])) {
                return self::htmlFromText($redactedContents);
            }
        }
        return $out;
    }

    public static function htmlFromText(?string $text): string
    {
        $paras = preg_split('/\n\s*\n/', trim((string)$text)) ?: [];
        return implode("\n", array_map(fn($p) => '<p>' . nl2br(e(trim($p))) . '</p>', array_filter($paras, fn($p) => trim($p) !== '')));
    }

    // ---------------------------------------------------------------- files

    public function applyFiles(PiiRedaction $redaction): void
    {
        $document = $redaction->document()->with('files')->first();
        if (!$document || $redaction->text_status !== PiiRedaction::STATUS_APPLIED) {
            $redaction->files_status = PiiRedaction::STATUS_SKIPPED;
            $redaction->save();
            return;
        }
        $plan = $redaction->plan;
        $actions = $plan['files'] ?? [];
        $originalFiles = $redaction->before['files'] ?? [];
        $forms = array_map(fn($r) => $r['surface'], $plan['replacements'] ?? []);
        $replacements = $plan['replacements'] ?? [];

        $ok = 0;
        $failed = 0;
        $todo = 0;
        foreach ($document->files as $file) {
            $action = $actions[(string)$file->id]['action'] ?? RedactionPlanner::ACTION_KEEP;
            if ($action === RedactionPlanner::ACTION_KEEP) {
                continue;
            }
            $todo++;
            if ($file->original_private_location && ($file->redacted_location || $action === RedactionPlanner::ACTION_WITHHOLD)) {
                $ok++; // already done (job retried)
                continue;
            }
            try {
                $extra = match ($action) {
                    RedactionPlanner::ACTION_REDACT_PDF => $this->redactPdfFile($file, $forms, false, $replacements, $originalFiles[$file->id] ?? null),
                    RedactionPlanner::ACTION_CONVERT_AND_REDACT => $this->redactPdfFile($file, $forms, true, $replacements),
                    RedactionPlanner::ACTION_REWRITE_TEXT => $this->rewriteText($file, $replacements),
                    RedactionPlanner::ACTION_RENDER_AND_REDACT => $this->renderAndRedact($file, $forms, $replacements),
                    default => [],
                };
                $this->withholdOriginal($file);
                $redaction->appendLog('file', 'applied', array_merge(['file_id' => $file->id, 'action' => $action], $extra));
                $ok++;
            } catch (\Throwable $e) {
                $redaction->appendLog('file', 'failed', ['file_id' => $file->id, 'action' => $action, 'error' => mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 1000)]);
                // Whatever happened, the original must not stay public.
                try {
                    $this->withholdOriginal($file);
                    $redaction->appendLog('file', 'withheld_after_failure', ['file_id' => $file->id]);
                } catch (\Throwable $e2) {
                    $redaction->appendLog('file', 'withhold_failed', ['file_id' => $file->id, 'error' => mb_substr($e2->getMessage(), 0, 500)]);
                }
                $failed++;
            }
            $redaction->save();
        }

        $redaction->files_status = match (true) {
            $todo === 0 => PiiRedaction::STATUS_SKIPPED,
            $failed === 0 => PiiRedaction::STATUS_APPLIED,
            $ok > 0 => PiiRedaction::STATUS_PARTIAL,
            default => PiiRedaction::STATUS_FAILED,
        };
        $redaction->save();
    }

    /** @return array{hits: array, pages: int, redacted_location: string, cells?: int} */
    private function redactPdfFile(File $file, array $forms, bool $convertFirst, array $replacements, ?array $before = null): array
    {
        $dir = $this->tempDir();
        $extra = [];
        try {
            $src = $dir . '/' . $this->safeBasename($file->location);
            // In the private bucket when an earlier redaction withheld it.
            file_put_contents($src, app(OriginalText::class)->bytes($file));
            if ($convertFirst) {
                // Spreadsheets clip and reformat cells when printed, so the
                // PDF pass alone can miss what stays readable: replace in the
                // cells first (legacy .xls via an .xlsx copy).
                $ext = $file->getExtension();
                if ($ext === 'xls') {
                    $src = $this->pdf->convertTo($src, $dir, 'xlsx');
                    $ext = 'xlsx';
                }
                if (in_array($ext, SpreadsheetRedactor::FORMATS, true)) {
                    $extra['cells'] = $this->sheets->redact($src, $ext, $replacements);
                }
                $src = $this->pdf->convertToPdf($src, $dir);
            }
            $out = $dir . '/' . Str::random(16) . '.pdf';
            $result = $this->pdf->redact($src, $out, $forms);
            if (!$convertFirst) {
                $this->verifyPdfHits($before, $forms, $result['hits']);
            }

            $baseName = pathinfo($file->name, PATHINFO_FILENAME) ?: 'fail';
            $key = Str::random(32) . '/' . $baseName . '.pdf';
            Storage::disk(config('pii.public_disk'))->put($key, file_get_contents($out));
            $file->redacted_location = $key;
            $file->save();
            return ['hits' => $result['hits'], 'pages' => $result['pages'], 'redacted_location' => $key] + $extra;
        } finally {
            $this->removeDir($dir);
        }
    }

    /**
     * OCR can miss the same text twice. Require enough matches to account
     * for the original extraction, even on a retry or superseding plan.
     * Other files and the filename may have their own unrelated forms.
     */
    private function verifyPdfHits(?array $before, array $forms, array $hits): void
    {
        if ($before === null) {
            throw new \RuntimeException('Cannot verify PDF without the original extraction');
        }
        $body = Grounding::normalize((string)($before['contents'] ?? ''));
        $html = Grounding::normalize((string)Grounding::stripHtml($before['html'] ?? null));
        foreach ($forms as $form) {
            $needle = Grounding::normalize($form);
            if ($needle === '') {
                continue;
            }
            $expected = max(substr_count($body, $needle), substr_count($html, $needle));
            if ($expected > 0 && (!is_int($hits[$form] ?? null) || $hits[$form] < $expected)) {
                throw new \RuntimeException('PDF verification failed: fewer matches than in the original extraction');
            }
        }
    }

    /**
     * .eml/.msg/.html: sanitised, replaced HTML rendition (verified by the
     * renderer), rendered to PDF, then the PDF redactor runs over it as a
     * second pass in case anything slipped into the rendering.
     *
     * @return array{hits: array, pages: int, redacted_location: string}
     */
    private function renderAndRedact(File $file, array $forms, array $replacements): array
    {
        $dir = $this->tempDir();
        try {
            $rendered = $dir . '/rendition.pdf';
            $this->messages->toPdf($this->messages->render($file, $replacements), $rendered);
            $out = $dir . '/redacted.pdf';
            $result = $this->pdf->redact($rendered, $out, $forms);

            $baseName = pathinfo($file->name, PATHINFO_FILENAME) ?: 'kiri';
            $key = Str::random(32) . '/' . $baseName . '.pdf';
            Storage::disk(config('pii.public_disk'))->put($key, file_get_contents($out));
            $file->redacted_location = $key;
            $file->save();
            return ['hits' => $result['hits'], 'pages' => $result['pages'], 'redacted_location' => $key];
        } finally {
            $this->removeDir($dir);
        }
    }

    /** @return array{redacted_location: string} */
    private function rewriteText(File $file, array $replacements): array
    {
        $key = Str::random(32) . '/' . basename($file->name);
        Storage::disk(config('pii.public_disk'))->put($key, (string)$file->contents);
        $file->redacted_location = $key;
        $file->save();
        return ['redacted_location' => $key];
    }

    /** Copy the original to the private bucket and delete it from the public one. */
    private function withholdOriginal(File $file): void
    {
        if ($file->original_private_location) {
            return;
        }
        $public = Storage::disk(config('pii.public_disk'));
        $private = Storage::disk(config('pii.private_disk'));
        if ($public->exists($file->location)) {
            $stream = $public->readStream($file->location);
            $private->writeStream($file->location, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
            $public->delete($file->location);
            app(\App\Lib\CdnPurge::class)->keys([$file->location]);
        }
        $file->original_private_location = $file->location;
        $file->original_withheld = true;
        $file->save();
    }

    // --------------------------------------------------------------- revert

    public function revert(PiiRedaction $redaction, string $by): void
    {
        $document = $redaction->document()->with('files.signatures')->first();
        $before = $redaction->before ?? [];
        if (!$document || $redaction->isReverted()) {
            return;
        }

        DB::transaction(function () use ($document, $redaction, $before, $by) {
            foreach ($before['document'] ?? [] as $col => $val) {
                $document->{$col} = $val;
            }
            foreach ($document->files as $file) {
                $b = $before['files'][$file->id] ?? $before['files'][(string)$file->id] ?? null;
                if ($b) {
                    $file->name = $b['name'];
                    $file->contents = $b['contents'];
                    $file->html = $b['html'];
                    $file->original_withheld = (bool)$b['original_withheld'];
                    $file->redacted_at = $b['redacted_at'] ?? null;
                }
                foreach ($file->signatures as $sig) {
                    $s = $before['signatures'][$sig->id] ?? $before['signatures'][(string)$sig->id] ?? null;
                    if ($s) {
                        $sig->name = $s['name'];
                        $sig->pno = $s['pno'];
                        $sig->save();
                    }
                }
                // Move originals back and drop redacted copies.
                if ($file->original_private_location) {
                    $public = Storage::disk(config('pii.public_disk'));
                    $private = Storage::disk(config('pii.private_disk'));
                    if ($private->exists($file->original_private_location)) {
                        $stream = $private->readStream($file->original_private_location);
                        $public->writeStream($file->location, $stream);
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                        $private->delete($file->original_private_location);
                    }
                    $file->original_private_location = null;
                }
                if ($file->redacted_location) {
                    Storage::disk(config('pii.public_disk'))->delete($file->redacted_location);
                    app(\App\Lib\CdnPurge::class)->keys([$file->redacted_location]);
                    $file->redacted_location = null;
                }
                $file->save();
            }
            $document->save();
            $document->ftsIndexSingle();
            $document->touch();

            $redaction->reverted_at = now();
            $redaction->reverted_by = $by;
            $redaction->appendLog('revert', 'applied', []);
            $redaction->save();
        });
    }

    // -------------------------------------------------------------- helpers

    private function tempDir(): string
    {
        $dir = storage_path('temp/pii_' . Str::random(12));
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("cannot create $dir");
        }
        return $dir;
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }

    private function safeBasename(string $location): string
    {
        $name = basename($location);
        return preg_replace('/[^\w.\-]+/u', '_', $name) ?: 'file';
    }
}

class LeftoverException extends \RuntimeException
{
    public function __construct(public array $leftover)
    {
        parent::__construct('Removed strings still present after redaction');
    }
}
