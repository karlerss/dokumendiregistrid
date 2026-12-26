<?php

namespace App\Lib\Pii;

interface PdfRedactor
{
    /**
     * Redact embedded and scanned text. Only return after reopening and
     * checking the output for surviving forms on both surfaces.
     *
     * @param array<int, array{surface: string, kind: string}> $forms
     * @return array{hits: array<string, int>, pages: int, evidence: array}
     * @throws \RuntimeException when conversion or verification fails
     */
    public function redact(string $inputPath, string $outputPath, array $forms): array;

    /** Re-open a saved candidate and validate every page against retained regions. */
    public function verify(string $path, array $forms, array $evidence): void;

    /**
     * Convert an office document to PDF; returns the produced path.
     *
     * @throws \RuntimeException
     */
    public function convertToPdf(string $inputPath, string $outputDir): string;

    /**
     * Convert an office document to another format LibreOffice can write
     * (e.g. "xlsx" for a legacy .xls); returns the produced path.
     *
     * @throws \RuntimeException
     */
    public function convertTo(string $inputPath, string $outputDir, string $format): string;
}
