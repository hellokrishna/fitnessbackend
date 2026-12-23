<?php

namespace App\Models;

class Assignment extends Base
{
    protected $casts = ['start_date' => 'date:Y-m-d', 'meals' => 'array'];
}
