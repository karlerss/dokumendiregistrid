<?php

namespace App\Lib\Parser;

class DirParser extends BaseParser
{
    public function parse(?int $parentId = null): array
    {
        $skips = ['.', '..', 'mimetype', 'manifest.xml', 'message.json', 'message.html', 'header.txt'];
        $files = [];
        foreach (array_diff(scandir($this->path), $skips) as $item) {
            $path = $this->path . '/' . $item;
            if (is_dir($path)) {
                $parser = new self($path);
            } elseif (!is_file($path)) {
                continue;
            } elseif (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'xml') {
                // Container metadata is not an attachment.
                if (!$parentId || !preg_match('/^signatures\d+\.xml$/i', $item)) {
                    continue;
                }
                $parser = new SignatureParser($path);
            } else {
                $parser = FileParser::forPath($path);
            }
            array_push($files, ...$parser->parse($parentId));
        }

        return $files;
    }
}
