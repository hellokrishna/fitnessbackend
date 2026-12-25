<?php

namespace App\Models;

class FitnessPlanRun extends Base
{
    protected $casts = ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
}
