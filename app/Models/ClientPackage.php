<?php

namespace App\Models;

class ClientPackage extends Base
{
    protected $casts = ['starts_at' => 'datetime', 'expires_at' => 'datetime'];

    public function ledger() { return $this->hasMany(CreditLedger::class); }
}
