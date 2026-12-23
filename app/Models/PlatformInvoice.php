<?php

namespace App\Models;

class PlatformInvoice extends Base
{
    protected $casts = ['paid_at' => 'datetime'];
    protected $hidden = ['proof_path'];

    public function trainer() { return $this->belongsTo(TrainerProfile::class, 'trainer_id'); }
}
