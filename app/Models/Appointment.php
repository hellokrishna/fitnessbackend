<?php

namespace App\Models;

class Appointment extends Base
{
    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime'];

    public function relationship() { return $this->belongsTo(Relationship::class); }
}
