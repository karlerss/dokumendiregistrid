<?php

namespace App\Console\Commands;

final class DocumentsOcr extends DocumentsParse
{
    protected $signature = 'documents:ocr {document} {--revision=} {--file=} {--pages= : One-based, comma-separated page numbers} {--force}';

    protected $description = 'Run private OCR on stored PDFs and images';
}
