<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentRevision extends Model
{
    protected $guarded = [];
    protected $casts = ['metadata' => 'array', 'files' => 'array', 'staged' => 'boolean', 'needs_review' => 'boolean'];

    public function document()
    {
        return $this->belongsTo(Document::class);
    }

    protected static function booted(): void
    {
        static::updating(fn() => throw new \LogicException('Document revisions are immutable.'));
    }
}
