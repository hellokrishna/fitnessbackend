<?php

namespace App\Domain;

use App\Models\ClientInvoice;
use App\Models\PlatformInvoice;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reward points as an append-only ledger. Rows are never edited: each cause (a workout, a purchase,
 * points spent on an invoice) has a `ref`, and settle() adds whatever brings that ref to its target.
 */
class Points
{
    public static function balance(string $owner): int
    {
        return (int) DB::table('point_entries')->where('owner_id', $owner)->sum('delta');
    }

    public static function held(string $owner, string $ref): int
    {
        return (int) DB::table('point_entries')->where('owner_id', $owner)->where('ref', $ref)->sum('delta');
    }

    public static function history(string $owner): array
    {
        return DB::table('point_entries')->where('owner_id', $owner)->orderByDesc('created_at')->orderByDesc('id')
            ->limit(30)->get(['id', 'delta', 'reason', 'created_at'])->all();
    }

    /** Safe to repeat: nothing is written when the ref already stands at the target. */
    public static function settle(string $owner, string $ref, int $target, string $reason): int
    {
        $rows = DB::table('point_entries')->where('owner_id', $owner)->where('ref', $ref);
        $delta = $target - (int) (clone $rows)->sum('delta');
        if ($delta === 0) {
            return 0;
        }
        $added = DB::table('point_entries')->insertOrIgnore([
            'id' => (string) Str::ulid(), 'owner_id' => $owner, 'delta' => $delta, 'reason' => $reason, 'ref' => $ref,
            'key' => $ref.'#'.$rows->count(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $added ? $delta : 0;
    }

    /** How many of `$balance` points may come off a price. A point is worth a fixed amount. */
    public static function usable(int $balance, int $priceMinor): int
    {
        $cap = intdiv($priceMinor * config('nexis.points.max_percent'), 100);

        return max(0, min($balance, intdiv($cap, config('nexis.points.value_minor'))));
    }

    public static function worth(int $points): int
    {
        return $points * config('nexis.points.value_minor');
    }

    // ---- client points, held per trainer because the trainer gives the discount ----

    public static function workoutDone(Relationship $rel, string $workoutId): int
    {
        $t = $rel->trainer;

        return $t->rewards_on ? self::settle($rel->id, "workout:$workoutId", (int) $t->points_workout, 'Workout completed') : 0;
    }

    /** A verified, fully paid package: the buyer earns, and so does whoever referred them (once). */
    public static function packagePaid(ClientInvoice $invoice): void
    {
        $rel = $invoice->relationship;
        $t = $rel->trainer;
        if (! $t->rewards_on) {
            return;
        }
        self::settle($rel->id, "package:{$invoice->id}", (int) $t->points_purchase, 'Package purchased');

        if ($rel->referred_by && ($referrer = Relationship::find($rel->referred_by)) && self::held($referrer->id, "referral:{$rel->id}") === 0) {
            if (self::settle($referrer->id, "referral:{$rel->id}", (int) $t->points_referral, 'A friend you referred joined')) {
                Access::notify($referrer->client->user_id, "You earned {$t->points_referral} points for referring a friend", '/client/packages');
            }
        }
    }

    /** Everything returned: points spent come back and points earned from this money are taken away. */
    public static function packageRefunded(ClientInvoice $invoice): void
    {
        $rel = $invoice->relationship;
        self::release($rel->id, $invoice->id);
        self::settle($rel->id, "package:{$invoice->id}", 0, 'Package refunded');
        if ($rel->referred_by && ! ClientInvoice::where('relationship_id', $rel->id)->whereIn('status', ['paid', 'part_refunded'])->exists()) {
            self::settle($rel->referred_by, "referral:{$rel->id}", 0, 'Referred friend was refunded');
        }
    }

    /** Points set aside for an invoice. Call with the owner's row locked. */
    public static function hold(string $owner, string $invoiceId, int $points): void
    {
        self::settle($owner, "redeem:$invoiceId", -$points, $points ? 'Used as a discount' : 'Points returned');
    }

    public static function release(string $owner, string $invoiceId): void
    {
        self::hold($owner, $invoiceId, 0);
    }

    // ---- trainer points, spent on Nexis invoices ----

    public static function trainerCode(TrainerProfile $trainer): string
    {
        if (! $trainer->trainer_code) {
            $trainer->forceFill(['trainer_code' => Str::upper(Str::random(8))])->save();
        }

        return $trainer->trainer_code;
    }

    /** Set once, before the invited trainer has ever paid. */
    public static function linkTrainer(TrainerProfile $trainer, ?string $code): bool
    {
        $by = $code ? TrainerProfile::where('trainer_code', Str::upper(trim($code)))->first() : null;
        if (! $by || $by->id === $trainer->id || $by->referred_by_trainer === $trainer->id || $trainer->referred_by_trainer
            || PlatformInvoice::where('trainer_id', $trainer->id)->where('status', 'paid')->exists()) {
            return false;
        }
        $trainer->forceFill(['referred_by_trainer' => $by->id])->save();

        return true;
    }

    /** Points are given when the invited trainer pays, so empty sign-ups earn nothing. */
    public static function trainerPaid(TrainerProfile $trainer): void
    {
        if (! $trainer->referred_by_trainer || ! ($by = TrainerProfile::find($trainer->referred_by_trainer))) {
            return;
        }
        $ref = "trainer-referral:{$trainer->id}";
        if (self::settle($by->id, $ref, config('nexis.points.trainer_referral'), 'A trainer you invited subscribed')) {
            Access::notify($by->user_id, 'You earned '.config('nexis.points.trainer_referral').' points: a trainer you invited subscribed', '/trainer/billing');
            self::settle($trainer->id, "trainer-welcome:{$trainer->id}", config('nexis.points.trainer_welcome'), 'Welcome bonus for joining by invitation');
        }
    }
}
