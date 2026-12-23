<?php

namespace App\Models;

class CommissionStatement extends Base
{
    protected $casts = [
        'period_start' => 'date:Y-m-d', 'period_end' => 'date:Y-m-d', 'due_on' => 'date:Y-m-d',
        'submitted_at' => 'datetime', 'settled_at' => 'datetime',
    ];

    protected $hidden = ['proof_path'];
    protected $appends = ['has_proof'];

    public function getHasProofAttribute(): bool { return (bool) $this->proof_path; }

    public function trainer() { return $this->belongsTo(TrainerProfile::class, 'trainer_id'); }

    public function entries() { return $this->hasMany(CommissionEntry::class, 'statement_id'); }
}
