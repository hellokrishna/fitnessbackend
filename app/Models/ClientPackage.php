<?php

namespace App\Models;

class ClientPackage extends Base
{
    protected $casts = ['starts_at' => 'datetime', 'expires_at' => 'datetime', 'ai_food' => 'boolean'];

    /** Whether the client holds an unexpired premium package from this trainer, on an active connection. */
    public static function includesAiFood(string $clientId, string $trainerId): bool
    {
        return static::where('ai_food', true)->where('expires_at', '>', now())
            ->whereIn('relationship_id', Relationship::where('client_id', $clientId)->where('trainer_id', $trainerId)->where('status', 'active')->select('id'))
            ->exists();
    }

    /** Whether the client holds any unexpired paid package from this trainer, on an active connection. */
    public static function paidFor(string $clientId, string $trainerId): bool
    {
        return static::where('expires_at', '>', now())
            ->whereIn('relationship_id', Relationship::where('client_id', $clientId)->where('trainer_id', $trainerId)->where('status', 'active')->select('id'))
            ->exists();
    }

    public function ledger() { return $this->hasMany(CreditLedger::class); }
}
