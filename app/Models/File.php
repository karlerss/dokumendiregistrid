<?php

namespace App\Models;

use App\Application\Documents\Revisions;
use App\Application\Documents\StageReplacement;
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
        if (!$this->publishedLocation()) {
            return null;
        }
        if (self::usesLocalPublication()) {
            return route('document.publication', [$this->document_id, $this->id, $this->publicationVersion()]);
        }
        return Storage::disk('r2')->url($this->publishedLocation());
    }

    public static function usesLocalPublication(): bool
    {
        return app()->environment('local') && config('pii.local_publication') === true
            && config('filesystems.disks.r2.driver') === 'local';
    }

    public function publishedLocation(): ?string
    {
        return $this->original_withheld ? $this->redacted_location : $this->location;
    }

    public function publicationVersion(): string
    {
        // A revert can restore an original to its old key. Invalidate its earlier link too.
        $operation = DB::table('publication_operations')->where('document_id', $this->document_id)
            ->where('location', $this->publishedLocation())->whereIn('operation', ['promote', 'restore'])
            ->where('status', 'done')->max('id');
        return Revisions::digest([$this->document_id, $this->id, $this->publishedLocation(), $operation]);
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

    /** @return File[] Staged snapshots pending verification and a decision. */
    public function replaceWith(string $newFilePath): array
    {
        return app(StageReplacement::class)->replace($this, $newFilePath);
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
