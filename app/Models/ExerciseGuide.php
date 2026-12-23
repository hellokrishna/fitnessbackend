<?php

namespace App\Models;

/** A trainer's own demonstration and coaching advice for one exercise. */
class ExerciseGuide extends Base
{
    protected $hidden = ['video_path'];

    protected $appends = ['has_video'];

    public function exercise()
    {
        return $this->belongsTo(Exercise::class);
    }

    public function getHasVideoAttribute(): bool
    {
        return $this->video_path !== null;
    }
}
