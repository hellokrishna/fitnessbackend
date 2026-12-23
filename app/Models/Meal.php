<?php

namespace App\Models;

class Meal extends Base
{
    protected $casts = ['items' => 'array', 'eaten_on' => 'date:Y-m-d'];
}
