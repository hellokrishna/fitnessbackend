<?php

namespace App\Models;

class Machine extends Base
{
    use HasImage;

    public function exercises() { return $this->belongsToMany(Exercise::class, 'exercise_machine'); }
}
