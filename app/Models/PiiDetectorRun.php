<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PiiDetectorRun extends Model
{
    protected $guarded = [];
    protected $casts = ['results' => 'array', 'truncated' => 'boolean'];
}
