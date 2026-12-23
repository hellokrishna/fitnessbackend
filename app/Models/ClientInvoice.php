<?php

namespace App\Models;

class ClientInvoice extends Base
{
    protected $casts = ['terms' => 'array'];

    public function relationship() { return $this->belongsTo(Relationship::class); }

    public function proofs() { return $this->hasMany(PaymentProof::class, 'invoice_id')->latest(); }

    public function payments() { return $this->hasMany(Payment::class, 'invoice_id'); }
}
