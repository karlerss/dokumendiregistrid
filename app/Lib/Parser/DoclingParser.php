<?php

namespace App\Lib\Parser;

use App\Domain\Parsing\Attachment;
use App\Domain\Parsing\TextConverter;
use App\Models\File;

class DoclingParser extends BaseParser
{
    public const OCR = self::class . ':ocr';

    public function tree(): Attachment
    {
        $result = $this->extract();
        if ($result !== null) {
            return $this->attachment($result['contents'], $result['html'],
                diagnostics: ['ocr' => $result['ocr'], 'confidence' => $result['confidence'] ?? null],
                parser: $result['ocr'] ? self::OCR : self::class);
        }

        $extension = strtolower(pathinfo($this->path, PATHINFO_EXTENSION));
        $fallback = match ($extension) {
            'pdf' => new PdfParser($this->path),
            'doc', 'docx' => new DocxParser($this->path),
            'rtf' => new RtfParser($this->path),
            'txt', 'text' => new TxtParser($this->path),
            default => null,
        };
        if (!$fallback) {
            $status = in_array($extension, File::IMAGE_EXTENSIONS, true) ? 'needs_ocr' : 'failed';
            return $this->attachment(status: $status, diagnostics: ['conversion_unavailable'], parser: FileParser::class);
        }
        $node = $fallback->tree();
        return new Attachment($node->name, $node->bytes, $node->parser, $node->contents, $node->html,
            status: $node->status === 'ok' ? 'fallback' : $node->status,
            diagnostics: ['fallback' => true] + $node->diagnostics);
    }

    /** Mail parsers may supply a decoded UTF-8 body. */
    public function extract(?string $body = null): ?array
    {
        $result = app(TextConverter::class)->docling($this->path, $body);
        if (isset($result['html'])) {
            $result['html'] = $this->extractBody($result['html'], 'UTF-8');
        }
        return $result;
    }
}
