<?php

namespace App\Models;

class AiRequest extends Base
{
    protected $casts = [
        'input' => 'encrypted:array', 'output' => 'encrypted:array', 'approved_output' => 'encrypted:array', 'reviewed_at' => 'datetime', 'cache_hit' => 'boolean',
    ];

    protected $hidden = ['image_path', 'input_hash'];

    public function trainer()
    {
        return $this->belongsTo(TrainerProfile::class, 'trainer_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
