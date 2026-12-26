<?php

namespace App\Lib\Parser;

use App\Domain\Parsing\Attachment;
use App\Domain\Parsing\TextConverter;

class DocxParser extends BaseParser
{
    public function tree(): Attachment
    {
        $contents = app(TextConverter::class)->office($this->path);
        return $contents === null
            ? $this->attachment(status: 'failed', diagnostics: ['office_conversion_failed'])
            : $this->attachment($contents);
    }
}
