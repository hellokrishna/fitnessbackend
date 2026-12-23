<?php

namespace App\Models;

class PromoCode extends Base
{
    protected $casts = ['is_active' => 'boolean', 'expires_on' => 'date:Y-m-d'];
}
