<?php

namespace App\Models;

class PushSubscription extends Base
{
    protected $hidden = ['endpoint', 'public_key', 'auth_token'];
}
