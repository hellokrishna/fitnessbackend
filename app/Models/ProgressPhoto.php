<?php

namespace App\Models;

class ProgressPhoto extends Base
{
    protected $casts = ['taken_on' => 'date:Y-m-d', 'shared_at' => 'datetime'];
    protected $hidden = ['path'];
}
