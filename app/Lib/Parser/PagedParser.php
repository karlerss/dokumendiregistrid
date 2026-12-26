<?php

namespace App\Lib\Parser;

use App\Domain\Parsing\Attachment;
use App\Domain\Parsing\PageReader;

final class PagedParser extends BaseParser
{
    public function tree(): Attachment
    {
        try {
            $result = app(PageReader::class)->read($this->path);
        } catch (\Throwable) {
            // An uninspectable child must not lose the rest of the container.
            return $this->attachment(status: 'failed', diagnostics: ['native_page_inspection_failed']);
        }
        $pages = $result['pages'];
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
