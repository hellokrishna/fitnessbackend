<?php

namespace App\Models;

class Workout extends Base
{
    protected $casts = ['exercises' => 'array', 'scheduled_date' => 'date:Y-m-d', 'completed_at' => 'datetime', 'started_at' => 'datetime', 'released_at' => 'datetime', 'paused_at' => 'datetime', 'rest_started_at' => 'datetime', 'reminder_disabled' => 'boolean'];

    public function logs()
    {
        return $this->hasMany(SetLog::class);
    }

    public function client()
    {
        return $this->belongsTo(ClientProfile::class, 'client_id');
    }

    public function assignment()
    {
        return $this->belongsTo(Assignment::class);
    }
}
