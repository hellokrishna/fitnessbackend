<?php

namespace App\Models;

class Notice extends Base
{
    protected $casts = ['read_at' => 'datetime'];
}
