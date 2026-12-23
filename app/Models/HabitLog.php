<?php

namespace App\Models;

class HabitLog extends Base
{
    protected $casts = ['logged_on' => 'date:Y-m-d'];
}
