<?php

namespace App\Models;

class NoticeDelivery extends Base
{
    protected $casts = ['essential' => 'boolean', 'next_attempt_at' => 'datetime', 'sent_at' => 'datetime'];
}
