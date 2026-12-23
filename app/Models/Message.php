<?php

namespace App\Models;

class Message extends Base
{
    protected $casts = ['read_at' => 'datetime'];
}
