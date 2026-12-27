<?php

namespace App\Http\Controllers;

use App\Application\Documents\ReviewOriginals;
use App\Application\Documents\Revisions;
use App\Lib\Compliance\DecisionException;
use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use League\Flysystem\UnableToReadFile;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class ReviewOriginalController
{
    public function __invoke(Request $request, Document $document, string $revision, string $file,
        ReviewOriginals $originals, Revisions $revisions): Response
    {
        $entry = $originals->files($document)[$file] ?? null;
        abort_unless($entry && (string)$entry['revision_id'] === $revision, 404);

        try {
            // Validate the bytes against the immutable revision before returning anything.
            $bytes = $revisions->original($entry);
        } catch (UnableToReadFile|DecisionException) {
            abort(404);
        }

        $name = basename(str_replace('\\', '/', $entry['name']));
        $name = preg_replace('/[\x00-\x1f\x7f]/', '_', $name) ?: 'original';
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $type = match (true) {
            $extension === 'pdf' && str_starts_with($bytes, '%PDF-') => 'application/pdf',
            $extension === 'txt' && mb_check_encoding($bytes, 'UTF-8') => 'text/plain; charset=UTF-8',
            default => 'application/octet-stream',
        };
        $download = $request->boolean('download') || $type === 'application/octet-stream';
        $fallback = 'original-'.$document->id.($type === 'application/octet-stream' ? '.bin' : '.'.$extension);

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
