<?php

namespace App\Lib\Parser;

use App\Domain\Parsing\Attachment;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class AsiceParser extends BaseParser
{
    public function tree(): Attachment
    {
        $zip = new ZipArchive();
        if ($zip->open($this->path) !== true) {
            throw new RuntimeException('Invalid signed container.');
        }

        $dir = storage_path('temp/asice_' . Str::random(32));
        $fs = new Filesystem();
        $fs->ensureDirectoryExists($dir, 0700);
        try {
            if (!$zip->extractTo($dir)) {
                throw new RuntimeException('Incomplete signed container.');
            }
            $signatures = [];
            foreach (glob($dir . '/META-INF/*') as $path) {
                if (preg_match('/^signatures\d*\.xml$/i', basename($path))) {
                    array_push($signatures, ...(new SignatureParser($path))->signatures());
                }
            }

            return $this->attachment(
                children: (new DirParser($dir, $this->standalone))->trees(['META-INF', 'mimetype']),
                signatures: $signatures, status: 'ok',
            );
        } finally {
            $zip->close();
            $fs->deleteDirectory($dir);
        }
    }
}
