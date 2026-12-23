<?php

namespace App\Domain;

use App\Models\Relationship;
use Illuminate\Support\Str;

/** Tells the trainer what a trainee did: once per trainee, kind and day, so a busy day does not flood them. */
class Activity
{
    public static function tell(?Relationship $rel, string $kind, string $did, ?string $tab = null): void
    {
        if (! $rel || $rel->status !== 'active') {
            return;
        }
        $day = now($rel->trainer->timezone)->toDateString();
        // In the app and on the phone only; an email for every meal would be too much.
        Lifecycle::once("activity:$kind:{$rel->id}:$day", $rel->trainer->user_id,
            Str::limit("{$rel->client->user->name} $did", 250),
            "/trainer/clients/{$rel->id}".($tab ? "?tab=$tab" : ''), email: false);
    }
}
