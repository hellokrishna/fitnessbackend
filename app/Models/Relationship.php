<?php

namespace App\Models;

class Relationship extends Base
{
    protected $casts = ['share_nutrition' => 'boolean', 'share_progress' => 'boolean', 'share_limitations' => 'boolean', 'started_at' => 'datetime', 'ended_at' => 'datetime'];

    public function trainer()
    {
        return $this->belongsTo(TrainerProfile::class, 'trainer_id');
    }

    public function client()
    {
        return $this->belongsTo(ClientProfile::class, 'client_id');
    }

    public function workouts()
    {
        return $this->hasMany(Workout::class);
    }
}
