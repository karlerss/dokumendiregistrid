<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Private, immutable inventory. Offsets are Unicode character indices within a surface. */
class DocumentContent extends Model
{
    protected $guarded = [];
    protected $casts = [
        'surfaces' => 'array',
        'sources' => 'array',
        'coverage' => 'array',
        'parse_ids' => 'array',
        'complete' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::updating(fn() => throw new \LogicException('Document inventories are immutable.'));
    }
}
