<?php

namespace App\Models;

class TrainerProfile extends Base
{
    public function user() { return $this->belongsTo(User::class); }
}
