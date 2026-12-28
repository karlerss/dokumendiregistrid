<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Durable dispatch intent. Do not copy document text, URLs or adapter errors into this record. */
final class PipelineTask extends Model
{
    protected $guarded = [];

    protected $casts = [
        'available_at' => 'datetime',
        'notified_at' => 'datetime',
        'attempts' => 'integer',
    ];

    public static function key(int $documentId, ?int $revisionId, string $kind, string $key): string
    {
        return hash('sha256', json_encode([$documentId, $revisionId, $kind, $key], JSON_THROW_ON_ERROR));
    }
}
