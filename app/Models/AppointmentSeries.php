<?php

namespace App\Models;

class AppointmentSeries extends Base
{
    protected $table = 'appointment_series';

    public function relationship() { return $this->belongsTo(Relationship::class); }
}
