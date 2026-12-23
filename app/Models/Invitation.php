<?php

namespace App\Models;

class Invitation extends Base
{
    protected $casts = ['reusable' => 'boolean', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    protected $hidden = ['token_hash'];
}
