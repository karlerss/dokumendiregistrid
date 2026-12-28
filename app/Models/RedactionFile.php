<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RedactionFile extends Model
{
    protected $guarded = [];

    protected $casts = ['text' => 'array', 'details' => 'array'];

    public function verifications(): HasMany
    {
        return $this->hasMany(RedactionVerification::class);
    }
}
