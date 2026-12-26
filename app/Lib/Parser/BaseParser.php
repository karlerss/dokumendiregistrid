<?php

namespace App\Lib\Parser;

use App\Application\Parsing\PersistTree;
use App\Domain\Parsing\Attachment;
use App\Models\File;
use Symfony\Component\DomCrawler\Crawler;

abstract class BaseParser
{
    public function __construct(public string $path, protected bool $standalone = false)
    {
    }

    /**
     * @return File[]
     */
    final public function parse(?int $parentId = null): array
    {
        return app(PersistTree::class)->ingest($this->tree(), $parentId);
    }

    abstract public function tree(): Attachment;

    protected function attachment(?string $contents = null, ?string $html = null, array $children = [],
        array $signatures = [], ?string $status = null, array $diagnostics = [], ?string $parser = null): Attachment
    {
        return new Attachment(
            basename($this->path), file_get_contents($this->path), $parser ?? static::class,
            $contents, $html, $children, $signatures,
            $status ?? (trim((string)$contents) === '' ? 'empty' : 'ok'), $diagnostics,
        );
    }

    /**
     * @param false|string $msgHtml
     * @return false|string
     */
    protected function extractBody(false|string $msgHtml, ?string $forceEncoding = null): string|false
    {
        $c = new Crawler();

        if (!$forceEncoding) {
            $matched = preg_match('/charset=(.*?)[";]/', $msgHtml, $matches);
            if ($matched) {
                $enc = $matches[1];
            } else {
                $enc = mb_detect_encoding($msgHtml);
            }

            $c->addHtmlContent($msgHtml, $enc);
        } else {
            $c->addHtmlContent($msgHtml, $forceEncoding);
        }

        if ($c->filter('body')->count() > 0) {
            $msgHtml = $c->filter('body')->html();
        }

        return $msgHtml;
    }
}
