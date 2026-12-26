<?php

namespace App\Lib\Parser;

use App\Models\File;

class FileParser extends BaseParser
{
    public static function forPath(string $path): BaseParser
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($extension) {
            'asice', 'bdoc' => new AsiceParser($path),
            'eml' => new EmlParser($path),
            'msg' => new MsgParser($path),
            'pdf', 'doc', 'docx', 'docm', 'dot', 'dotx', 'dotm', 'rtf',
            'xls', 'xlsx', 'xlsm', 'xlt', 'xltx', 'xltm', 'csv',
            'ppt', 'pptx', 'pptm', 'pps', 'ppsx', 'ppsm', 'pot', 'potx', 'potm',
            'odt', 'ods', 'odp', 'ott', 'ots', 'otp',
            'html', 'htm', 'xhtml', 'mht', 'mhtml', 'txt', 'text', 'md', 'markdown',
            'adoc', 'asciidoc', 'tex', 'latex', 'epub', 'vtt', 'ics', 'ical', 'icalendar', 'ifb' => new DoclingParser($path),
            default => in_array($extension, File::IMAGE_EXTENSIONS, true) ? new DoclingParser($path) : new self($path),
        };
    }

    public function parse(?int $parentId = null): array
    {
        $file = File::query()->create([
            'location' => File::store($this->path),
            'name' => basename($this->path),
            'contents' => null,
            'parent_id' => $parentId,
            'parsed_with' => self::class,
        ]);
        return [$file];
    }
}
