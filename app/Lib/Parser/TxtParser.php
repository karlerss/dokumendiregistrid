<?php

namespace App\Lib\Parser;

use App\Domain\Parsing\Attachment;

class TxtParser extends BaseParser
{

    public function tree(): Attachment
    {
        $bytes = file_get_contents($this->path);
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            return $this->attachment(status: 'failed', diagnostics: ['invalid_encoding']);
        }
        return $this->attachment($bytes);
    }
}
