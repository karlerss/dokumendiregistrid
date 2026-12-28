<?php

namespace App\Lib\Parser;

use App\Domain\Parsing\Attachment;
use App\Domain\Parsing\PageReader;

final class PagedParser extends BaseParser
{
    /** A retry may reuse native evidence from the same revision, version and options. */
    public function tree(array $previous = []): Attachment
    {
        $failed = array_keys(array_filter($previous, fn (array $page) => $page['status'] === 'failed'));
        try {
            $result = app(PageReader::class)->read($this->path, $failed);
            if ($failed && $result['count'] !== count($previous)) {
                throw new \RuntimeException('Page count changed during inspection.');
            }
        } catch (\Throwable) {
            // An uninspectable child must not lose the rest of the container.
            return new Attachment(
                basename($this->path), file_get_contents($this->path), self::class,
                status: 'failed', diagnostics: ['native_page_inspection_failed'], pages: $previous,
            );
        }
        $pages = array_replace($previous, $result['pages']);
        $statuses = array_column($pages, 'status');
        return new Attachment(
            basename($this->path), file_get_contents($this->path), self::class,
            status: match (true) {
                in_array('failed', $statuses, true) => 'failed',
                in_array('needs_ocr', $statuses, true) => 'needs_ocr',
                default => 'ok',
            },
            diagnostics: ['page_count' => $result['count']], pages: $pages,
        );
    }
}
