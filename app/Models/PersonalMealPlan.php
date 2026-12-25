<?php

namespace App\Models;

class PersonalMealPlan extends Base
{
    protected $casts = ['items' => 'array', 'planned_on' => 'date:Y-m-d', 'logged_at' => 'datetime'];
}
