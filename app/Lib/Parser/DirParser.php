<?php

namespace App\Lib\Parser;

use App\Application\Parsing\PersistTree;
use App\Domain\Parsing\Attachment;

class DirParser
{
    public function __construct(public string $path, private bool $standalone = false) {}

    /** @return list<Attachment> */
    public function trees(array $skip = []): array
    {
        $trees = [];
        foreach (array_diff(scandir($this->path), ['.', '..', ...$skip]) as $item) {
            $path = $this->path . '/' . $item;
            if (is_link($path)) {
                throw new \RuntimeException('Unexpected symbolic link in attachment directory.');
            }
            if (is_dir($path)) {
                array_push($trees, ...(new self($path, $this->standalone))->trees());
            } elseif (is_file($path)) {
                $trees[] = FileParser::forPath($path, $this->standalone)->tree();
            }
        }
        return $trees;
    }

    public function parse(?int $parentId = null): array
    {
        return app(PersistTree::class)->ingest($this->trees(), $parentId);
    }
}
