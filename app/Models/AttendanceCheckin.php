<?php

namespace App\Models;

class AttendanceCheckin extends Base
{
    protected $casts = ['checked_in_at' => 'datetime', 'decided_at' => 'datetime'];

    public function appointment() { return $this->belongsTo(Appointment::class); }
}
