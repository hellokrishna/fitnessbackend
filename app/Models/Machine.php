<?php

namespace App\Models;

class Machine extends Base
{
    public function exercises() { return $this->belongsToMany(Exercise::class, 'exercise_machine'); }
}
