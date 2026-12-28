<?php

namespace App\Lib\Pii;

use Illuminate\Support\Facades\Process;

/**
 * PDF redaction through PyMuPDF (bin/redact_pdf.py) and office-to-PDF
 * conversion through LibreOffice.
 */
class PyMuPdfRedactor implements PdfRedactor
{
    public function redact(string $inputPath, string $outputPath, array $forms): array
    {
        $out = $this->invoke($inputPath, $outputPath, array_values($forms));
        if (!is_array($out['hits'] ?? null) || !is_array($out['evidence'] ?? null)
            || count($out['evidence']) !== $out['pages'] || !is_file($outputPath) || !filesize($outputPath)) {
            throw new \RuntimeException('Missing PDF redaction evidence');
        }

        return $out;
    }

    public function verify(string $path, array $forms, array $evidence): void
    {
        $out = $this->invoke('--verify', $path, compact('forms', 'evidence'));
        if (count($evidence) !== $out['pages']) {
            throw new \RuntimeException('PDF page count changed');
        }
    }

    private function invoke(string $source, string $path, array $payload): array
    {
        $formsFile = $path.'.forms.json';
        file_put_contents($formsFile, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        try {
            $languages = array_map('trim', config('services.docling.ocr_languages'));
            $result = Process::timeout(300)->env(['PII_OCR_LANGUAGES' => implode('+', $languages)])->run([
                config('pii.python'), __DIR__.'/bin/redact_pdf.py', $source, $path, $formsFile,
            ]);
        } finally {
            @unlink($formsFile);
        }
        $out = json_decode($result->output(), true);
        if (!$result->successful() || ($out['verified'] ?? false) !== true || ($out['pages'] ?? 0) < 1) {
            throw new \RuntimeException('The PDF worker could not verify the candidate');
        }

        return $out;
    }

    public function convertToPdf(string $inputPath, string $outputDir): string
    {
        return $this->convertTo($inputPath, $outputDir, 'pdf');
    }

    public function convertTo(string $inputPath, string $outputDir, string $format): string
    {
        $result = Process::timeout(300)->env(['HOME' => $outputDir])->run([
            config('pii.soffice'), '-env:UserInstallation=file://'.$outputDir.'/office-profile', '--headless', '--norestore', '--convert-to', $format, '--outdir', $outputDir, $inputPath,
        ]);
        $expected = $outputDir . '/' . pathinfo($inputPath, PATHINFO_FILENAME) . '.' . $format;
        if (!$result->successful() || !file_exists($expected)) {
            throw new \RuntimeException('soffice conversion failed: ' . trim($result->errorOutput() ?: $result->output()));
        }
        return $expected;
    }
}
