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
        $formsFile = $outputPath . '.forms.json';
        file_put_contents($formsFile, json_encode(array_values($forms), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        try {
            $languages = array_map('trim', config('services.docling.ocr_languages'));
            $result = Process::timeout(300)->env(['PII_OCR_LANGUAGES' => implode('+', $languages)])->run([
                config('pii.python'), __DIR__ . '/bin/redact_pdf.py', $inputPath, $outputPath, $formsFile,
            ]);
        } finally {
            @unlink($formsFile);
        }
        if (!$result->successful()) {
            throw new \RuntimeException('redact_pdf.py failed: ' . trim($result->errorOutput() ?: $result->output()));
        }
        $out = json_decode($result->output(), true);
        if (($out['verified'] ?? false) !== true || !is_array($out['hits'] ?? null)
            || ($out['pages'] ?? 0) < 1 || !is_file($outputPath) || !filesize($outputPath)) {
            throw new \RuntimeException('redact_pdf.py did not return a verified PDF');
        }
        return ['hits' => $out['hits'], 'pages' => (int)$out['pages']];
    }

    public function convertToPdf(string $inputPath, string $outputDir): string
    {
        return $this->convertTo($inputPath, $outputDir, 'pdf');
    }

    public function convertTo(string $inputPath, string $outputDir, string $format): string
    {
        $result = Process::timeout(300)->env(['HOME' => sys_get_temp_dir()])->run([
            config('pii.soffice'), '--headless', '--norestore', '--convert-to', $format, '--outdir', $outputDir, $inputPath,
        ]);
        $expected = $outputDir . '/' . pathinfo($inputPath, PATHINFO_FILENAME) . '.' . $format;
        if (!$result->successful() || !file_exists($expected)) {
            throw new \RuntimeException('soffice conversion failed: ' . trim($result->errorOutput() ?: $result->output()));
        }
        return $expected;
    }
}
