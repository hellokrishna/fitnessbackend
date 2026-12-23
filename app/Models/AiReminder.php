<?php

namespace App\Models;

class AiReminder extends Base
{
    protected $casts = ['weekdays' => 'array', 'active' => 'boolean', 'last_sent_on' => 'date:Y-m-d'];

    public function relationship()
    {
        return $this->belongsTo(Relationship::class);
    }
}
