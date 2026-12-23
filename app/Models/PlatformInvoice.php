<?php

namespace App\Models;

class PlatformInvoice extends Base
{
    protected $casts = ['paid_at' => 'datetime'];
    protected $hidden = ['proof_path'];
    protected $appends = ['has_proof'];

    public function getHasProofAttribute(): bool { return (bool) $this->proof_path; }

    public function trainer() { return $this->belongsTo(TrainerProfile::class, 'trainer_id'); }
}
