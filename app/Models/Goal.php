<?php

namespace App\Models;

class Goal extends Base
{
    protected $casts = ['target_date' => 'date:Y-m-d'];
}
