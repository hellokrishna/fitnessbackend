<?php

namespace App\Models;

class AvailabilityException extends Base
{
    protected $casts = ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
}
