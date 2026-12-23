<?php

namespace App\Models;

class PaymentMethod extends Base
{
    protected $casts = ['is_active' => 'boolean'];
    protected $hidden = ['qr_path'];
    protected $appends = ['has_qr'];

    public function getHasQrAttribute(): bool { return (bool) $this->qr_path; }
}
