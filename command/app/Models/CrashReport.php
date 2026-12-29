<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A fault reported by agent phones, one row per fault and build. */
class CrashReport extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['offline' => 'boolean', 'reporters' => 'array', 'first_seen' => 'datetime', 'last_seen' => 'datetime'];
    }
}
