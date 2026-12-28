<?php

namespace App\Lib\Parser;

use App\Domain\Parsing\Attachment;
use App\Models\File;

class FileParser extends BaseParser
{
    public static function forPath(string $path, bool $standalone = false): BaseParser
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        // Explicit parsing must describe OCR omissions without starting OCR.
        if ($standalone && in_array($extension, ['pdf', ...File::IMAGE_EXTENSIONS], true)) {
            return new PagedParser($path);
        }

        return match ($extension) {
            'asice', 'bdoc' => new AsiceParser($path, $standalone),
            'eml' => new EmlParser($path, $standalone),
            'msg' => new MsgParser($path, $standalone),
            'pdf', 'doc', 'docx', 'docm', 'dot', 'dotx', 'dotm', 'rtf',
            'xls', 'xlsx', 'xlsm', 'xlt', 'xltx', 'xltm', 'csv',
            'ppt', 'pptx', 'pptm', 'pps', 'ppsx', 'ppsm', 'pot', 'potx', 'potm',
            'odt', 'ods', 'odp', 'ott', 'ots', 'otp',
            'html', 'htm', 'xhtml', 'mht', 'mhtml', 'txt', 'text', 'md', 'markdown',
            'adoc', 'asciidoc', 'tex', 'latex', 'epub', 'vtt', 'ics', 'ical', 'icalendar', 'ifb' => new DoclingParser($path),
            default => in_array($extension, File::IMAGE_EXTENSIONS, true) ? new DoclingParser($path) : new self($path),
        };
    }

    public function tree(): Attachment
    {
        return $this->attachment(status: 'unsupported');
    }
}
