<?php

namespace App\Http\Controllers;

use App\Application\Documents\ReviewOriginals;
use App\Application\Documents\Revisions;
use App\Http\Responses\ReviewFileResponse;
use App\Lib\Compliance\DecisionException;
use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use League\Flysystem\UnableToReadFile;

final class ReviewOriginalController
{
    public function __invoke(Request $request, Document $document, string $revision, string $file,
        ReviewOriginals $originals, Revisions $revisions): Response
    {
        $entry = $originals->find($document, $revision, $file);
        abort_unless($entry, 404);

        try {
            // Validate the bytes against the immutable revision before returning anything.
            $bytes = $revisions->original($entry);
        } catch (UnableToReadFile|DecisionException) {
            abort(404);
        }

        return ReviewFileResponse::make($request, $bytes, $entry['name'], 'original-'.$document->id);
    }
}
