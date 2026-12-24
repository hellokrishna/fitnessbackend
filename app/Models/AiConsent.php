<?php

namespace App\Models;

class AiConsent extends Base
{
    public const PURPOSES = ['coaching_data', 'food_photo', 'reminders', 'smart_ai'];

    protected $casts = ['granted_at' => 'datetime', 'revoked_at' => 'datetime'];

    public static function has(string $clientId, string $purpose): bool
    {
        return static::granted()->where('client_id', $clientId)->where('purpose', $purpose)->exists();
    }

    public function scopeGranted($query)
    {
        return $query->whereNotNull('granted_at')->whereNull('revoked_at');
    }
}
