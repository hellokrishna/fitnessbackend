<?php

namespace App\Http\Controllers;

use App\Models\Relationship;
use App\Models\TrainerSubscription;

class ConnectionRules
{
    /** One active primary trainer per client (spec §2.2) and the plan's client limit. */
    public static function activate(Relationship $rel): void
    {
        abort_if(Relationship::where('client_id', $rel->client_id)->where('status', 'active')->whereKeyNot($rel->id)->lockForUpdate()->exists(),
            409, 'This client already has an active trainer.');
        $limit = TrainerSubscription::where('trainer_id', $rel->trainer_id)->where('state', 'active')->latest()->first()?->terms['client_limit'] ?? null;
        abort_if($limit && $rel->status !== 'active' && Relationship::where('trainer_id', $rel->trainer_id)->where('status', 'active')->count() >= $limit,
            409, 'The trainer has reached the client limit of their plan.');
        $rel->update(['status' => 'active', 'started_at' => now(), 'ended_at' => null]);
    }
}
