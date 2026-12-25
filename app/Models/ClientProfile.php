<?php

namespace App\Models;

class ClientProfile extends Base
{
    protected $casts = ['limitations' => 'encrypted', 'date_of_birth' => 'date:Y-m-d', 'workout_reminders_enabled' => 'boolean'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
