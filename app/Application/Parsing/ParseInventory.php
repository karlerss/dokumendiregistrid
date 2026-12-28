<?php

namespace App\Application\Parsing;

use App\Lib\Pii\Grounding;
use App\Models\DocumentContent;
use App\Models\DocumentRevision;
use App\Models\FileParseResult;
use Illuminate\Support\Collection;

/** Merge page-level OCR into native evidence without replacing other pages or public text. */
final class ParseInventory
{
    /** @return array<int,array> keyed by revision file ID */
    public function latest(DocumentRevision $revision): array
    {
        $files = [];
        $results = FileParseResult::where('revision_id', $revision->id)
            ->select(['id', 'file_id', 'stage', 'version', 'options', 'status', 'contents', 'html', 'pages', 'signatures', 'diagnostics'])
            ->where(fn ($query) => $query->where('stage', 'parse')->orWhere('status', '!=', 'unsupported'))
            ->orderByDesc('id')->get()->groupBy('file_id');
        foreach ($results as $fileId => $rows) {
            $files[$fileId] = $this->combine($rows);
        }
        return $files;
    }

    /**
     * Recover the individual layers behind merged page surfaces. Use the
     * inventory's exact parse IDs, including any page-specific OCR retries.
     *
     * @return array<string,array{parse:string,ocr:string}>
     */
    public function pageLayers(DocumentContent $content): array
    {
        $mixed = array_filter($content->parse_ids ?? [], fn (array $ids) => count($ids) > 1);
        if (!$mixed) {
            return [];
        }

        $layers = [];
        $rows = FileParseResult::where('revision_id', $content->revision_id)
            ->whereIntegerInRaw('id', array_merge(...array_values($mixed)))
            ->select(['file_id', 'stage', 'pages'])->orderByDesc('id')->cursor();
        foreach ($rows as $row) {
            foreach ($row->pages ?? [] as $number => $page) {
                // As in combine(), the newest result wins per page.
                $layers["page:$row->file_id:$number"][$row->stage] ??= $page['text'];
            }
        }
        return array_filter($layers, fn (array $page) => isset($page['parse'], $page['ocr']));
    }

    private function combine(Collection $rows): array
    {
        $parses = $rows->where('stage', 'parse');
        $parse = $parses->first(fn ($row) => $row->version === ParseFile::VERSION && $row->options === ParseFile::options());
        $stale = !$parse && $parses->isNotEmpty();
        $native = $parse?->pages ?? [];
        ksort($native);
        foreach ($native as $number => $page) {
            if ($page['status'] === 'ok' && trim($page['text']) === '') {
                $native[$number]['status'] = 'needs_ocr';
            }
        }
        $pages = $native;
        $count = $parse?->diagnostics['page_count'] ?? count($pages);
        $nativeFailures = array_keys(array_filter($native, fn ($page) => $page['status'] === 'failed'));
        $ids = $parse ? [$parse->id] : [];
        $ocr = [];
        $failedRequests = [];
        $failure = false;
        foreach ($rows->where('stage', 'ocr') as $result) {
            if ($result->version !== RunOcr::VERSION
                || array_diff_key($result->options, ['pages' => true]) !== RunOcr::options()) {
                continue;
            }
            if (!$result->pages) {
                if (!$native && !$ocr) {
                    $failure = true;
                    $ids[] = $result->id;
                }
                // A failed process has no output pages. Pin the failure to its
                // requested pages until each has a newer result.
                foreach ($result->options['pages'] ?: array_keys($native) as $number) {
                    if (isset($native[$number]) && !isset($ocr[$number])) {
                        $failedRequests[$number] ??= $result->id;
                    }
                }
                continue;
            }
            foreach (array_diff_key($result->pages, $ocr) as $number => $page) {
                $count = max($count, $result->diagnostics['page_count']);
                $ocr[$number] = $result->id;
                if ($page['status'] === 'ok' && trim($page['text']) === '') {
                    $page['status'] = 'empty';
                }
                $original = $native[$number]['text'] ?? '';
                if (trim($original) !== '' && !str_contains(Grounding::normalize($page['text']), Grounding::normalize($original))) {
                    // OCR can omit embedded text. Retain the native source too.
                    $page['text'] = rtrim($original) . "\n" . $page['text'];
                    $page['native_words'] = $native[$number]['words'];
                }
                $pages[$number] = $page;
            }
        }
        foreach ($failedRequests as $number => $id) {
            $pages[$number]['status'] = 'failed';
            $ids[] = $id;
        }
        for ($number = 1; $number <= $count; $number++) {
            $pages[$number] ??= ['text' => '', 'status' => 'needs_ocr', 'words' => []];
        }
        ksort($pages);
        $statuses = array_column($pages, 'status');
        $status = match (true) {
            $failure || $stale || $parse?->status === 'failed' || ($parse?->diagnostics['tree_mismatch'] ?? false) => 'failed',
            in_array('failed', $statuses, true) => 'failed',
            in_array('needs_ocr', $statuses, true) => 'needs_ocr',
            in_array('empty', $statuses, true) => 'empty',
            count($pages) > 0 => 'ok',
            default => $parse?->status ?? 'needs_ocr',
        };
        $ids = array_unique([...$ids, ...array_values($ocr)]);
        sort($ids);
        return [
            'id' => $ids ? max($ids) : $rows->first()->id, 'result_ids' => $ids,
            'contents' => $parse?->contents, 'html' => $parse?->html, 'pages' => $pages,
            'signatures' => $parse?->signatures ?? [], 'status' => $status,
            'tree_mismatch' => $parse?->diagnostics['tree_mismatch'] ?? false,
            'native_failures' => $nativeFailures,
            'native_inspected' => $count > 0 && !$nativeFailures && array_keys($native) === range(1, $count),
            'complete' => in_array($status, ['ok', 'fallback'], true),
        ];
    }
}
