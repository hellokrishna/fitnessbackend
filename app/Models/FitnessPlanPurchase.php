<?php

namespace App\Models;

class FitnessPlanPurchase extends Base
{
    protected $casts = ['original' => 'array', 'content' => 'array', 'paid_on' => 'date:Y-m-d'];

    protected $hidden = ['original', 'content', 'proof_path'];

    public function listing()
    {
        return $this->belongsTo(FitnessPlanListing::class, 'listing_id');
    }

    public function client()
    {
        return $this->belongsTo(ClientProfile::class);
    }

    public function runs()
    {
        return $this->hasMany(FitnessPlanRun::class, 'purchase_id');
    }
}
