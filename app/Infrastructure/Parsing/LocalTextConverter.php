<?php

namespace App\Infrastructure\Parsing;

use App\Domain\Parsing\TextConverter;
use App\Models\File;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

final class LocalTextConverter implements TextConverter
{
    public function office(string $path): ?string
    {
        $profile = sys_get_temp_dir() . '/soffice-' . Str::random(32);
        try {
            $result = Process::timeout(300)->env(['LANG' => 'C.UTF-8'])->run([
                config('pii.soffice'), '-env:UserInstallation=file://' . $profile, '--headless', '--cat', $path,
            ]);
            return $result->successful() && !str_contains($result->errorOutput(), 'Error:') ? $result->output() : null;
        } catch (\Throwable) {
            return null;
        } finally {
            (new Filesystem())->deleteDirectory($profile);
        }
    }

    public function docling(string $path, ?string $body = null): ?array
    {
        $url = config('services.docling.url');
        if (!$url || $body === '') {
            return null;
        }

        $ext = $body === null ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : 'html';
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
            ? fopen($path, 'rb')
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
            'html' => is_string($html) && $html !== '' ? $html : null,
            'confidence' => is_numeric($ocrScore) ? (float)$ocrScore : null,
            'ocr' => $ocr && ($image || $ocrScore !== null),
        ];
    }
}
