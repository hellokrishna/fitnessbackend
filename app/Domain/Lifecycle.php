<?php

namespace App\Domain;

use App\Models\ClientPackage;
use App\Models\CommissionStatement;
use App\Models\PlatformInvoice;
use App\Models\PlatformPlan;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Scheduled subscription and expiry work. Every step is safe to run repeatedly. */
class Lifecycle
{
    public static function run(): array
    {
        return [
            'renewal_invoices' => self::renewals(),
            'commission_statements' => Commissions::billPreviousMonth(),
            'states_changed' => self::syncStates(),
            'reminders' => self::reminders(),
        ];
    }

    /** The paid period that currently ends last, per trainer. */
    private static function currentSubscriptions()
    {
        return TrainerSubscription::whereIn('state', ['active', 'trial'])->whereNotNull('ends_at')->orderByDesc('ends_at')->get()->unique('trainer_id');
    }

    public static function renewals(): int
    {
        $created = 0;
        $horizon = now()->addDays(config('finance.renewal_lead_days'));
        foreach (self::currentSubscriptions()->filter(fn ($s) => $s->ends_at->lte($horizon)) as $current) {
            $created += DB::transaction(function () use ($current) {
                $trainer = TrainerProfile::lockForUpdate()->find($current->trainer_id);
                if (! $trainer || $trainer->commercial_state === 'cancelled' || $trainer->review_state !== 'approved') {
                    return 0;
                }
                if (PlatformInvoice::where('renews_subscription_id', $current->id)->exists()
                    || PlatformInvoice::where('trainer_id', $trainer->id)->whereIn('status', ['issued', 'submitted'])->exists()) {
                    return 0;
                }
                // Long-lapsed subscriptions are not billed automatically; the trainer chooses a plan again.
                if ($current->ends_at->copy()->addDays($current->terms['grace_days'] ?? 0)->isPast()) {
                    return 0;
                }
                $plan = PlatformPlan::where('is_active', true)->find($current->plan_id);
                if (! $plan || $plan->price_minor < 1) {
                    return 0;
                }
                $sub = TrainerSubscription::create([
                    'trainer_id' => $trainer->id, 'plan_id' => $plan->id,
                    'terms' => $plan->only(['name', 'billing_interval', 'currency', 'price_minor', 'onboarding_fee_minor', 'commission_bps', 'client_limit', 'grace_days']),
                ]);
                $invoice = PlatformInvoice::create([
                    'trainer_id' => $trainer->id, 'subscription_id' => $sub->id, 'renews_subscription_id' => $current->id,
                    'number' => Access::number('NX'), 'currency' => $plan->currency, 'amount_minor' => $plan->price_minor,
                ]);
                Access::audit(null, 'platform_invoice.renewal_issued', $invoice);
                Access::notify($trainer->user_id, "Your Nexis renewal invoice {$invoice->number} is ready", '/trainer/billing');

                return 1;
            });
        }

        return $created;
    }

    /** Stored commercial_state follows the dates, and the trainer is told once per change. */
    public static function syncStates(): int
    {
        $changed = 0;
        foreach (self::currentSubscriptions() as $sub) {
            $trainer = TrainerProfile::find($sub->trainer_id);
            if (! $trainer || $trainer->commercial_state === 'cancelled') {
                continue;
            }
            $state = Access::commercialState($trainer);
            if ($state === $trainer->commercial_state) {
                continue;
            }
            $trainer->update(['commercial_state' => $state]);
            Access::audit(null, 'trainer.commercial_state', $trainer, ['after' => $state]);
            if (in_array($state, ['grace', 'expired'])) {
                self::once("subscription:{$sub->id}:$state", $trainer->user_id,
                    $state === 'grace' ? 'Your Nexis plan has ended and is in its grace period' : 'Your Nexis plan has expired. Renew to resume coaching tools', '/trainer/billing');
            }
            $changed++;
        }

        return $changed;
    }

    public static function reminders(): int
    {
        $sent = 0;
        $until = now()->addDays(config('finance.reminder_days'));

        foreach (self::currentSubscriptions()->filter(fn ($s) => $s->ends_at->isFuture() && $s->ends_at->lte($until)) as $sub) {
            if ($trainer = TrainerProfile::find($sub->trainer_id)) {
                $on = $sub->ends_at->copy()->setTimezone($trainer->timezone)->format('j M Y');
                $sent += self::once("subscription:{$sub->id}:expiring", $trainer->user_id, "Your Nexis plan ends on $on", '/trainer/billing');
            }
        }

        foreach (ClientPackage::where('expires_at', '>', now())->where('expires_at', '<=', $until)->lazyById() as $package) {
            $rel = Relationship::find($package->relationship_id);
            if (! $rel || $rel->status !== 'active') {
                continue;
            }
            $client = $rel->client;
            $on = $package->expires_at->copy()->setTimezone($client->timezone)->format('j M Y');
            $name = Str::limit($package->name, 60);
            $sent += self::once("package:{$package->id}:expiring:client", $client->user_id, "Your package $name expires on $on", '/client/packages');
            $sent += self::once("package:{$package->id}:expiring:trainer", $rel->trainer->user_id,
                Str::limit("{$client->user->name}: package $name expires on $on", 250), "/trainer/clients/{$rel->id}");
        }

        foreach (CommissionStatement::where('status', 'issued')->where('due_on', '<', Commissions::today())->get() as $statement) {
            $sent += self::once("statement:{$statement->id}:overdue", $statement->trainer->user_id, "Commission statement {$statement->number} is overdue", '/trainer/billing');
        }

        return $sent;
    }

    /** The unique key makes a reminder go out at most once, even with overlapping runs. */
    public static function once(string $key, int $userId, string $title, string $link, bool $email = true): int
    {
        return DB::transaction(function () use ($key, $userId, $title, $link, $email) {
            $new = DB::table('reminder_logs')->insertOrIgnore(['id' => (string) Str::ulid(), 'key' => $key, 'created_at' => now(), 'updated_at' => now()]);
            if ($new) {
                Access::notify($userId, $title, $link, email: $email);
            }

            return (int) $new;
        });
    }
}
