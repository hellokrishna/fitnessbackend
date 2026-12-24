<?php

namespace App\Models;

class SmartAiNote extends Base
{
    protected $attributes = ['cache_hit' => false];

    protected $casts = ['output' => 'array', 'cache_hit' => 'boolean'];
}
