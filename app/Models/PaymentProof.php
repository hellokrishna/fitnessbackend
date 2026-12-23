<?php

namespace App\Models;

class PaymentProof extends Base
{
    protected $casts = ['paid_on' => 'date:Y-m-d'];
    protected $hidden = ['proof_path'];

    public function invoice() { return $this->belongsTo(ClientInvoice::class, 'invoice_id'); }
}
