<?php

namespace App\Lib\Parser;

use App\Domain\Parsing\Attachment;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class MsgParser extends BaseParser
{

    public function tree(): Attachment
    {
        $fs = new Filesystem();
        $dir = storage_path('temp/files_' . Str::random(32));
        $fs->ensureDirectoryExists($dir, 0700);
        try {
            $this->runExtractor($this->path, $dir);
            $output = $fs->directories($dir);
            if (count($output) !== 1) {
                throw new \RuntimeException('Incomplete MSG extraction.');
            }
            $bodyPath = $output[0] . '/message.html';
            $result = (new DoclingParser($this->path))->extract();
            if ($result !== null) {
                $html = $result['html'];
                $contents = $result['contents'];
            } elseif (is_file($bodyPath)) {
                $raw = file_get_contents($bodyPath);
                $html = $this->extractBody($raw);
                $contents = \Soundasleep\Html2Text::convert($raw, ['ignore_errors' => true]);
            } else {
                $html = '';
                $contents = null;
            }

            $hasBody = $contents !== null;
            $header = $output[0] . '/header.txt';
            if ($this->standalone && is_file($header)) {
                $contents = mb_scrub(file_get_contents($header), 'UTF-8') . "\n" . $contents;
            }
            return $this->attachment(
                $contents, $html, (new DirParser($output[0], $this->standalone))->trees(['message.json', 'message.html', 'header.txt']),
                status: !$hasBody ? 'failed' : ($result === null ? 'fallback' : null),
                diagnostics: ['fallback' => $result === null],
            );
        } finally {
            $fs->deleteDirectory($dir);
        }
    }

    protected function runExtractor(string $msgPath, string $outDir): void
    {
        $process = Process::timeout(300)->run([
            config('pii.python'), '-m', 'extract_msg', $msgPath, '--out=' . $outDir,
            '--use-filename', '--html', '--save-header',
        ]);
        if (!$process->successful()) {
            throw new \RuntimeException('MSG extractor failed.');
        }
    }
}
