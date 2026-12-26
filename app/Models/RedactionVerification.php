<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RedactionVerification extends Model
{
    protected $guarded = [];

    protected $casts = ['checks' => 'array', 'passed' => 'boolean'];
}
