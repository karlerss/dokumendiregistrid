<?php

namespace App\Models;

use App\Lib\Parser\FileParser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class File extends Model
{
    use HasFactory;

    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'tif', 'tiff'];

    protected $guarded = [];

    protected $casts = [
        'original_withheld' => 'boolean',
        'redacted_at' => 'datetime',
    ];

    public static function store(string $path): string
    {
        $name = basename($path);
        $rand = Str::random(32);
        Storage::disk('r2')->put("$rand/$name", file_get_contents($path));
        return "$rand/$name";
    }

    public function removeRemoteFile()
    {

    }

    /**
     * Public URL of the file, or null when the original has been withheld by
     * a PII redaction and no redacted copy exists (yet).
     */
    public function getUrlAttribute()
    {
        if ($this->original_withheld) {
            return $this->redacted_location ? Storage::disk('r2')->url($this->redacted_location) : null;
        }
        return Storage::disk('r2')->url($this->location);
    }

    public function isWithheld(): bool
    {
        return (bool)$this->original_withheld && !$this->redacted_location;
    }

    public function children()
    {
        return $this->hasMany(File::class, 'parent_id');
    }

    public function signatures()
    {
        return $this->hasMany(Signature::class);
    }

    public function document()
    {
        return $this->belongsTo(Document::class);
    }

    public function delete()
    {
        $purge = [];
        DB::transaction(function () use (&$purge) {
            // Recursively delete children first
            foreach ($this->children as $child) {
                $child->delete();
            }
            $this->signatures()->delete();
            $location = $this->location;
            $redacted = $this->redacted_location;
            $private = $this->original_private_location;
            parent::delete();
            if ($private) {
                Storage::disk('r2_private')->delete($private);
            } else {
                Storage::disk('r2')->delete($location);
                $purge[] = $location;
            }
            if ($redacted) {
                Storage::disk('r2')->delete($redacted);
                $purge[] = $redacted;
            }
        });
        // Children purged their own keys in their own delete().
        app(\App\Lib\CdnPurge::class)->keys($purge);
    }

    /**
     * Replace this file with a new uploaded file.
     * Deletes this file and its children (db + remote), parses the new file,
     * preserves the parent_id, and reindexes the document.
     *
     * @param string $newFilePath Path to the new file on disk
     * @return File[] The newly created files
     */
    public function replaceWith(string $newFilePath): array
    {
        $document = $this->document;
        $parentId = $this->parent_id;

        // Delete this file and all its children
        $this->delete();

        $parsed = FileParser::forPath($newFilePath)->parse($parentId);

        // Associate new files with the document
        $document->files()->saveMany($parsed);

        // Reindex the document FTS
        $document->ftsIndexSingle();

        return $parsed;
    }

    public function isImage()
    {
        return in_array($this->getExtension(), self::IMAGE_EXTENSIONS, true);
    }

    public function getExtension(): string
    {
        return mb_strtolower(pathinfo($this->name, PATHINFO_EXTENSION));
    }

}
