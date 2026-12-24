<?php

namespace App\Models;

class Invitation extends Base
{
    protected $casts = ['reusable' => 'boolean', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];

    protected $hidden = ['token_hash'];

    public function trainer()
    {
        return $this->belongsTo(TrainerProfile::class, 'trainer_id');
    }

    public function status(): string
    {
        if ($this->revoked_at) {
            return 'revoked';
        }
        if (! $this->reusable && $this->uses > 0) {
            return 'used';
        }
        if ($this->expires_at->isPast()) {
            return 'expired';
        }

        return 'pending';
    }
}
