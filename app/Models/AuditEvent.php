<?php

namespace App\Models;

class AuditEvent extends Base
{
    protected $casts = ['meta' => 'array'];
}
