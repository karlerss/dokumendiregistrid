<?php

namespace App\Lib\Parser;

use App\Domain\Parsing\Attachment;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

class PdfParser extends BaseParser
{

    public function tree(): Attachment
    {
        $contents = $this->getTextWithPdfbox($this->path);
        return $this->attachment($contents, $this->extractBody($this->getHtmlWithPdfbox($this->path)),
            status: $contents === null ? 'failed' : (trim($contents) === '' ? 'needs_ocr' : 'ok'));
    }

    public function getTextWithPdfbox(string $path)
    {
        $fs = new Filesystem();
        $dir = storage_path('temp/pdfbox_' . Str::random(32));
        $fs->ensureDirectoryExists($dir, 0700);
        try {
            $outFile = $dir . '/text.txt';
            $this->runPdfboxText($path, $outFile);
            return is_file($outFile) ? file_get_contents($outFile) : null;
        } finally {
            $fs->deleteDirectory($dir);
        }
    }

    public function getHtmlWithPdfbox(string $path)
    {
        $out = $this->runPdfboxHtml($path);

        if ($out === null || $out === false) {
            return '';
        }

        return $this->clean($out);
    }

    protected function runPdfboxText(string $path, string $outFile): void
    {
        [$path, $binary, $redirectStdErr] = $this->getCommandParts($path);
        $outFileArg = escapeshellarg($outFile);

        shell_exec("LANG=C.UTF-8 java -jar $binary export:text -i=$path$redirectStdErr -o=$outFileArg");
    }

    protected function runPdfboxHtml(string $path): ?string
    {
        [$path, $binary, $redirectStdErr] = $this->getCommandParts($path);

        return shell_exec("LANG=C.UTF-8 java -jar $binary export:text -html -console -i=$path$redirectStdErr");
    }

    private function clean(string $text): string
    {
        $text = str_replace('The encoding parameter is ignored when writing html output.', '', $text);
        $text = str_replace('The encoding parameter is ignored when writing to the console.', '', $text);
        return $text;
    }

    /**
     * @param string $path
     * @return array
     */
    private function getCommandParts(string $path): array
    {
        $path = escapeshellarg($path);
        $binary = __DIR__ . '/bin/pdfbox-app-3.0.2.jar';

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $redirectStdErr = '';
        } else {
            $redirectStdErr = ' 2> /dev/null';
        }
        return [$path, $binary, $redirectStdErr];
    }
}
