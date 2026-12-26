<?php

namespace App\Application\Pipeline;

use App\Application\Detection\BuildDocumentContent;
use App\Application\Parsing\ParseInventory;
use App\Lib\Pii\Grounding;
use App\Models\DocumentRevision;
use App\Models\File;
use RuntimeException;

/** Repair private evidence for a revision already pinned and locked by the scheduler. */
final class RepairCoverage
{
    public function __construct(
        private Workflow $workflow,
        private ParseInventory $inventory,
        private BuildDocumentContent $content,
    ) {}

    public function run(DocumentRevision $revision, int $attempt): string
    {
        if ($revision->needs_review) {
            return 'review';
        }

        $options = ['actor' => 'coverage-repair', 'attempt' => $attempt];
        $files = $revision->files;
        $parents = array_flip(array_filter(array_column($files, 'parent_id')));
        $results = $this->inventory->latest($revision);
        $paged = [];
        $parsed = $retry = false;
        foreach ($files as $id => $file) {
            $extension = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
            $result = $results[$id] ?? null;
            if (in_array($extension, ['pdf', ...File::IMAGE_EXTENSIONS], true)) {
                // Even a full-looking conversion can omit a scanned page or image.
                $paged[] = $id;
                if (!empty($result['native_inspected'])) {
                    continue;
                }
            } elseif ($result) {
                if ($result['status'] !== 'failed' || $result['tree_mismatch']) {
                    continue;
                }
            } elseif (($file['status'] ?? null) !== 'failed') {
                $container = in_array($extension, ['asice', 'bdoc', 'ddoc', 'zip'], true)
                    && (isset($parents[$id]) || !empty($file['signatures']));
                if ($container || trim((string)$file['contents']) !== ''
                    || trim((string)Grounding::stripHtml($file['html'])) !== '') {
                    continue;
                }
            }

            $parsed = true;
            if (!$this->process($revision, 'parse', $options + ['file' => $id])) {
                $retry = true;
            }
        }

        if ($parsed) {
            $results = $this->inventory->latest($revision);
        }
        foreach ($paged as $id) {
            $result = $results[$id] ?? null;
            if (empty($result['native_inspected'])) {
                $retry = true;
                if (empty($result['native_failures'])) {
                    // A partial OCR-only inventory lists unknown pages as
                    // gaps. Wait for native inspection before selecting them.
                    continue;
                }
            }
            // A native read failure must be retried before trusting OCR on
            // that page. Other pages can still make progress on this pass.
            $pages = [];
            foreach ($result['pages'] ?? [] as $number => $page) {
                if ($page['status'] !== 'ok' && !in_array($number, $result['native_failures'], true)) {
                    $pages[] = $number;
                }
            }
            if ($pages && !$this->process($revision, 'ocr', $options + [
                'file' => $id, 'pages' => $pages, 'force' => true,
            ])) {
                $retry = true;
            }
        }

        $content = $this->content->handle($revision);
        if (in_array('unsupported', $content->coverage, true) || in_array(true, array_column($results, 'tree_mismatch'), true)) {
            return 'review';
        }
        if ($retry || array_intersect(['failed', 'needs_ocr'], $content->coverage)) {
            return 'retry';
        }
        foreach ($content->coverage as $key => $status) {
            if ($status === 'empty' && str_starts_with($key, 'page:')) {
                return 'retry';
            }
        }
        return $content->complete ? 'done' : 'review';
    }

    /** A recorded stage failure must not block other files in this attempt. */
    private function process(DocumentRevision $revision, string $stage, array $options): bool
    {
        try {
            $this->workflow->run($revision, [$stage], $options);
            return true;
        } catch (RuntimeException) {
            return false;
        }
    }
}
