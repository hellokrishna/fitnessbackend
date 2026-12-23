<?php

namespace App\Models;

class SmartAiSubscription extends Base
{
    protected $casts = ['paid_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime', 'starts_at' => 'datetime', 'expires_at' => 'datetime'];

    protected $hidden = ['proof_path'];

    public function client() { return $this->belongsTo(ClientProfile::class, 'client_id'); }

    /** When the trainee's approved access ends, or null without any. Renewals run one after another. */
    public static function activeUntil(string $clientId): ?\Illuminate\Support\Carbon
    {
        return static::where('client_id', $clientId)->where('status', 'active')->where('expires_at', '>', now())
            ->orderByDesc('expires_at')->first()?->expires_at;
    }
}
