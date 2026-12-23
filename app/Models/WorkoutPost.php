<?php

namespace App\Models;

class WorkoutPost extends Base
{
    protected $hidden = ['path'];

    public function sender() { return $this->belongsTo(User::class, 'sender_id'); }
}
