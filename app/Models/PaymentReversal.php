<?php

namespace App\Models;

class PaymentReversal extends Base
{
    protected $casts = ['refunded_on' => 'date:Y-m-d'];

    public function payment() { return $this->belongsTo(Payment::class); }

    public function invoice() { return $this->belongsTo(ClientInvoice::class, 'invoice_id'); }
}
