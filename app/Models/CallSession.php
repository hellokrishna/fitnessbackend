<?php

namespace App\Models;

class CallSession extends Base
{
    protected $casts = [
        'answered_at' => 'datetime', 'ended_at' => 'datetime', 'caller_seen_at' => 'datetime', 'callee_seen_at' => 'datetime',
    ];

    public function relationship()
    {
        return $this->belongsTo(Relationship::class);
    }
}
