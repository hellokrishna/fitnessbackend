<?php

namespace App\Models;

class NotificationPreference extends Base
{
    protected $casts = ['email' => 'boolean', 'push' => 'boolean', 'sms' => 'boolean'];
}
