<?php

namespace App\Models;

class Feature extends Base
{
    protected $casts = ['released' => 'boolean', 'global_enabled' => 'boolean', 'default_enabled' => 'boolean'];
}
