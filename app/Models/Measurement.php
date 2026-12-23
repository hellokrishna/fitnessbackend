<?php

namespace App\Models;

class Measurement extends Base
{
    protected $casts = ['measured_on' => 'date:Y-m-d'];
}
