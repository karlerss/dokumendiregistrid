<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A null matter records an explicit return to the model's classification. */
final class PiiMatterOverride extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(fn() => throw new \LogicException('Matter corrections are append-only.'));
        static::deleting(fn() => throw new \LogicException('Clear a matter correction with a new record.'));
    }
}
