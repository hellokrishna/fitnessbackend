<?php

namespace App\Models;

class PersonalRoutine extends Base
{
    protected $casts = ['days' => 'array', 'archived' => 'boolean'];

    protected $hidden = ['request_key'];
}
