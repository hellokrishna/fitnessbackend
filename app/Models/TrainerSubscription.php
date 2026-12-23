<?php

namespace App\Models;

class TrainerSubscription extends Base
{
    protected $casts = ['terms' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
}
