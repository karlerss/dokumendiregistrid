<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Private, append-only evidence for one file in a pinned revision. */
class FileParseResult extends Model
{
    protected $guarded = [];

    protected $casts = [
        'options' => 'array',
        'pages' => 'array',
        'signatures' => 'array',
        'attachments' => 'array',
        'diagnostics' => 'array',
    ];
}
