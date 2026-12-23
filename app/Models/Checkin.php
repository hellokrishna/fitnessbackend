<?php

namespace App\Models;

class Checkin extends Base
{
    protected $casts = ['checked_on' => 'date:Y-m-d', 'pain_flag' => 'boolean'];
}
