<?php

namespace App\Lib\Parser;

use App\Domain\Parsing\Attachment;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use PhpMimeMailParser\Parser;

class EmlParser extends BaseParser
{

    public function tree(): Attachment
    {
        $p = new Parser();
        $p->setPath($this->path);

        // Mailparse has decoded the bytes to UTF-8. Drop the original charset
        // declaration and keep headers separate for the redaction renderer.
        $html = $this->extractBody($p->getMessageBody('html'), 'UTF-8');
        $body = $html ?: nl2br(e($p->getMessageBody('text')));
        $result = (new DoclingParser($this->path))->extract($body);

        $dir = storage_path('temp/attachments_' . Str::random(32));
        $fs = new Filesystem();
        $fs->ensureDirectoryExists($dir, 0700);
        try {
            $p->saveAttachments($dir);
            $text = $result['contents'] ?? \Soundasleep\Html2Text::convert($body, ['ignore_errors' => true]);
            return $this->attachment(
                $text, $result['html'] ?? $html, (new DirParser($dir, $this->standalone))->trees(),
                status: $result === null && trim($text) !== '' ? 'fallback' : null,
                diagnostics: ['fallback' => $result === null],
            );
        } finally {
            $fs->deleteDirectory($dir);
        }
    }
}
