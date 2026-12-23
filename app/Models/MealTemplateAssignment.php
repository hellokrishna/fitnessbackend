<?php

namespace App\Models;

class MealTemplateAssignment extends Base
{
    protected $casts = ['snapshot' => 'array', 'acknowledged_at' => 'datetime'];
}
