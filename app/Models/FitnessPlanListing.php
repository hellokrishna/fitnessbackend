<?php

namespace App\Models;

class FitnessPlanListing extends Base
{
    protected $casts = ['content' => 'array', 'price_minor' => 'integer'];

    protected $hidden = ['content'];

    public function trainer()
    {
        return $this->belongsTo(TrainerProfile::class);
    }
}
