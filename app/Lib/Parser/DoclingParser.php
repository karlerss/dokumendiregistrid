<?php

namespace App\Lib\Parser;

use App\Models\File;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DoclingParser extends BaseParser
{
    // OCR text is searchable, but cannot be removed by searching a PDF text layer.
    public const OCR = self::class . ':ocr';

    public function parse(?int $parentId = null): array
    {
        $result = $this->extract();
        if ($result === null) {
            $fallback = match (strtolower(pathinfo($this->path, PATHINFO_EXTENSION))) {
                'pdf' => new PdfParser($this->path),
                'doc', 'docx' => new DocxParser($this->path),
                'rtf' => new RtfParser($this->path),
                'txt', 'text' => new TxtParser($this->path),
                default => new FileParser($this->path),
            };
            return $fallback->parse($parentId);
        }

        return [File::query()->create([
            'location' => File::store($this->path),
            'name' => basename($this->path),
            'contents' => $result['contents'],
            'html' => $result['html'],
            'parent_id' => $parentId,
            'parsed_with' => $result['ocr'] ? self::OCR : self::class,
        ])];
    }

    /**
     * Mail parsers can pass a decoded body instead of the original container.
     * @return array{contents: string, html: ?string, ocr: bool}|null
     */
    public function extract(?string $body = null): ?array
    {
        $url = config('services.docling.url');
        if (!$url || $body === '') {
            return null;
        }

        $ext = $body === null ? strtolower(pathinfo($this->path, PATHINFO_EXTENSION)) : 'html';
        $image = in_array($ext, File::IMAGE_EXTENSIONS, true);
        $ocr = config('services.docling.ocr') && ($image || $ext === 'pdf');
        if ($image && !$ocr) {
            return null;
        }

        $fields = [
            ['name' => 'to_formats', 'contents' => 'text'],
            ['name' => 'to_formats', 'contents' => 'html'],
            'image_export_mode' => 'placeholder',
            'include_images' => 'false',
            'do_ocr' => $ocr ? 'true' : 'false',
            'force_ocr' => 'false',
        ];
        if ($ocr) {
            $fields['ocr_preset'] = 'tesseract';
            foreach (config('services.docling.ocr_languages') as $language) {
                $fields[] = ['name' => 'ocr_lang', 'contents' => trim($language)];
            }
        }

        // Send bytes with a neutral filename. Never give the service a URL to fetch.
        $input = $body === null
            ? fopen($this->path, 'rb')
            : '<html><head><meta charset="UTF-8"></head><body>' . $body . '</body></html>';
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)
                ->timeout(config('services.docling.timeout'))
                ->attach('files', $input, 'document.' . $ext)
                ->post(rtrim($url, '/') . '/v1/convert/file', $fields);
        } catch (ConnectionException) {
            Log::warning('Docling unavailable, using fallback', ['extension' => $ext]);
            return null;
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
        }

        $data = $response->json();
        $text = $data['document']['text_content'] ?? null;
        if (!$response->successful() || ($data['status'] ?? null) !== 'success' || !is_string($text)) {
            Log::warning('Docling conversion failed, using fallback', [
                'extension' => $ext, 'http_status' => $response->status(),
            ]);
            return null;
        }
        // Empty output is expected for e.g. logos in email signatures.
        if (trim($text) === '') {
            return null;
        }

        $html = $data['document']['html_content'] ?? null;
        // A null score means no OCR cells. Treat missing provenance conservatively.
        $ocrScore = data_get($data, 'confidence.ocr_score', 'unknown');
        return [
            'contents' => $text,
            'html' => is_string($html) && $html !== '' ? $this->extractBody($html, 'UTF-8') : null,
            'ocr' => $ocr && ($image || $ocrScore !== null),
        ];
    }
}
