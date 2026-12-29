<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A six-digit sign-in code for field staff, kept only as a hash. */
class SignInCode extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }
}
