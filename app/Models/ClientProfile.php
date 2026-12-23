<?php

namespace App\Models;

class ClientProfile extends Base
{
    protected $casts = ['limitations' => 'encrypted', 'date_of_birth' => 'date:Y-m-d'];

    public function user() { return $this->belongsTo(User::class); }
}
