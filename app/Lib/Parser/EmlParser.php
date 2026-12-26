<?php

namespace App\Lib\Parser;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use PhpMimeMailParser\Parser;

class EmlParser extends BaseParser
{

    public function parse(?int $parentId = null): array
    {
        $p = new Parser();
        $p->setPath($this->path);

        // Mailparse has decoded the bytes to UTF-8. Drop the original charset
        // declaration and keep headers separate for the redaction renderer.
        $html = $this->extractBody($p->getMessageBody('html'), 'UTF-8');
        $body = $html ?: nl2br(e($p->getMessageBody('text')));
        $result = (new DoclingParser($this->path))->extract($body);

        $file = \App\Models\File::query()->create([
            'location' => \App\Models\File::store($this->path),
            'name' => basename($this->path),
            'contents' => $result['contents'] ?? \Soundasleep\Html2Text::convert($body, ['ignore_errors' => true]),
            'html' => $result['html'] ?? $html,
            'parent_id' => $parentId,
            'parsed_with' => self::class,
        ]);

        $dir = storage_path('temp/attachments_' . Str::random(10));
        $fs = new Filesystem();
        $fs->ensureDirectoryExists($dir);
        try {
            $p->saveAttachments($dir);
            return [$file, ...(new DirParser($dir))->parse($file->id)];
        } finally {
            $fs->deleteDirectory($dir);
        }
    }
}
