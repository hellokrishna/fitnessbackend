<?php

namespace App\Models;

class Workout extends Base
{
    protected $casts = ['exercises' => 'array', 'scheduled_date' => 'date:Y-m-d', 'completed_at' => 'datetime', 'started_at' => 'datetime', 'released_at' => 'datetime'];

    public function logs() { return $this->hasMany(SetLog::class); }

    public function assignment() { return $this->belongsTo(Assignment::class); }
}
