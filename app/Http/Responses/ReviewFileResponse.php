<?php

namespace App\Http\Responses;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class ReviewFileResponse
{
    public static function make(Request $request, string $bytes, string $name, string $fallback): Response
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1f\x7f]/', '_', $name) ?: 'original';
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $type = match (true) {
            $extension === 'pdf' && str_starts_with($bytes, '%PDF-') => 'application/pdf',
            $extension === 'txt' && mb_check_encoding($bytes, 'UTF-8') => 'text/plain; charset=UTF-8',
            default => 'application/octet-stream',
        };
        $download = $request->boolean('download') || $type === 'application/octet-stream';
        $fallback = preg_match('/[^\x20-\x7e]|%/', $name)
            ? $fallback.($type === 'application/octet-stream' ? '.bin' : '.'.$extension)
            : $name;

        return response($bytes, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => HeaderUtils::makeDisposition($download ? 'attachment' : 'inline', $name, $fallback),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, noarchive',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }
}
