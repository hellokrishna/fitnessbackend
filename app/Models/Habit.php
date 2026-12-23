<?php

namespace App\Models;

class Habit extends Base
{
    protected $casts = ['weekdays' => 'array', 'is_active' => 'boolean'];

    public function logs() { return $this->hasMany(HabitLog::class); }
}
