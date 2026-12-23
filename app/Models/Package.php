<?php

namespace App\Models;

class Package extends Base
{
    protected $casts = ['is_active' => 'boolean', 'ai_food' => 'boolean'];
}
