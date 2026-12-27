<?php

namespace App\Http\Controllers;

use App\Application\Documents\Revisions;
use App\Http\Responses\ReviewFileResponse;
use App\Models\Document;
use App\Models\File;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToReadFile;

final class ReviewPublicationController
{
    public function __invoke(Request $request, Document $document, string $file, string $version,
        Revisions $revisions): Response
    {
        abort_unless(File::usesLocalPublication() && !$document->isRemoved(), 404);
        abort_if($revisions->head($document->id)?->transition, 404);

        $entry = $document->files()->whereKey($file)->firstOrFail();
        $location = $entry->publishedLocation();
        abort_unless($location && hash_equals($entry->publicationVersion(), $version), 404);

        try {
            $bytes = Storage::disk('r2')->get($location);
        } catch (UnableToReadFile) {
            abort(404);
        }
        abort_unless(is_string($bytes), 404);

        // A redacted Office document may now be a PDF. Use the promoted file's name.
        $name = $entry->original_withheld ? basename($location) : $entry->name;
        return ReviewFileResponse::make($request, $bytes, $name, 'file-'.$document->id);
    }
}
