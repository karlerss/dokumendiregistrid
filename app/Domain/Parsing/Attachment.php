<?php

namespace App\Domain\Parsing;

/** A single parsed original. Nested files outlive their temporary directories. */
final readonly class Attachment
{
    /** @param list<self> $children */
    public function __construct(
        public string $name,
        public string $bytes,
        public string $parser,
        public ?string $contents = null,
        public ?string $html = null,
        public array $children = [],
        public array $signatures = [],
        public string $status = 'ok',
        public array $diagnostics = [],
        public array $pages = [],
    ) {}

    /** Only private parse results may hold this tree. Never serialize original bytes. */
    public function evidence(): array
    {
        return [
            'name' => $this->name,
            'hash' => hash('sha256', $this->bytes),
            'parsed_with' => $this->parser,
            'contents' => $this->contents,
            'html' => $this->html,
            'signatures' => $this->signatures,
            'status' => $this->status,
            'diagnostics' => $this->diagnostics,
            'pages' => $this->pages,
            'children' => array_map(fn (self $child) => $child->evidence(), $this->children),
        ];
    }
}
