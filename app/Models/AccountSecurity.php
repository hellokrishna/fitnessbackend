<?php

namespace App\Models;

class AccountSecurity extends Base
{
    protected $hidden = ['totp_secret', 'recovery_codes'];

    protected $casts = ['totp_secret' => 'encrypted', 'recovery_codes' => 'array', 'totp_confirmed_at' => 'datetime', 'password_set' => 'boolean'];

    public static function of(int $userId): self
    {
        return static::firstOrCreate(['user_id' => $userId])->refresh();
    }
}
