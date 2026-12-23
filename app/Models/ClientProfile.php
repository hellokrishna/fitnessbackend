<?php

namespace App\Models;

class ClientProfile extends Base
{
    protected $casts = ['limitations' => 'encrypted'];

    public function user() { return $this->belongsTo(User::class); }
}
