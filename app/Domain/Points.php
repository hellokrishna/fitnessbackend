<?php

namespace App\Domain;

use App\Models\ClientInvoice;
use App\Models\ClientProfile;
use App\Models\PlatformInvoice;
use App\Models\PlatformSetting;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reward points as an append-only ledger. Rows are never edited: each cause (a workout, a purchase,
 * points spent on an invoice) has a `ref`, and settle() adds whatever brings that ref to its target.
 */
class Points
{
    /** Every number the Super Admin controls, with the config value until one is saved. */
    public static function rules(): array
    {
        $saved = PlatformSetting::where('key', 'like', 'points.%')->pluck('value', 'key');

        return collect(config('nexis.points'))->map(fn ($default, $name) => (int) ($saved["points.$name"] ?? $default))->all();
    }

    public static function rule(string $name): int
    {
        return self::rules()[$name];
    }

    /** An action pays once. Changing a rule later never re-prices what was already earned. */
    private static function award(string $owner, string $ref, string $rule, string $reason): int
    {
        return self::held($owner, $ref) === 0 ? self::settle($owner, $ref, self::rule($rule), $reason) : 0;
    }

    public static function balance(string $owner): int
    {
        return (int) DB::table('point_entries')->where('owner_id', $owner)->sum('delta');
    }

    /** Net collected and redeemed points, including reversals and returned reservations. */
    public static function wallet(string $owner): array
    {
        $totals = DB::table('point_entries')->where('owner_id', $owner)
            ->selectRaw('COALESCE(SUM(delta), 0) AS balance, COALESCE(SUM(CASE WHEN ref LIKE ? THEN -delta ELSE 0 END), 0) AS redeemed', ['redeem:%'])
            ->first();
        $balance = (int) $totals->balance;
        $redeemed = (int) $totals->redeemed;

        return ['balance' => $balance, 'collected' => $balance + $redeemed, 'redeemed' => $redeemed, 'history' => self::history($owner)];
    }

    public static function clientWallet(?Relationship $relationship): array
    {
        $rules = self::rules();

        return [
            'rewards_on' => (bool) $relationship?->trainer->rewards_on,
            'points_workout' => $rules['workout'],
            'points_referral' => $rules['referral'],
            'points_purchase' => $rules['purchase'],
            'value_minor' => $rules['value_minor'],
            'max_percent' => $rules['max_percent'],
        ] + ($relationship ? self::wallet($relationship->id) : ['balance' => 0, 'collected' => 0, 'redeemed' => 0, 'history' => []]);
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
        $cap = intdiv($priceMinor * self::rule('max_percent'), 100);

        return max(0, min($balance, intdiv($cap, self::rule('value_minor'))));
    }

    public static function worth(int $points): int
    {
        return $points * self::rule('value_minor');
    }

    // ---- client points, held per trainer because the trainer gives the discount ----

    public static function workoutDone(Relationship $rel, string $workoutId): int
    {
        return $rel->trainer->rewards_on ? self::award($rel->id, "workout:$workoutId", 'workout', 'Workout completed') : 0;
    }

    /** A verified, fully paid package: the buyer earns, and so does whoever referred them (once). */
    public static function packagePaid(ClientInvoice $invoice): void
    {
        $rel = $invoice->relationship;
        if (! $rel->trainer->rewards_on) {
            return;
        }
        self::award($rel->id, "package:{$invoice->id}", 'purchase', 'Package purchased');

        if ($rel->referred_by && ($referrer = Relationship::find($rel->referred_by))) {
            if ($earned = self::award($referrer->id, "referral:{$rel->id}", 'referral', 'A friend you referred joined')) {
                Access::notify($referrer->client->user_id, "You earned $earned points for referring a friend", '/client/packages');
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
        self::trainerJoined($trainer->fresh());

        return true;
    }

    /** Attach an invited trainee to the trainer whose code they used. */
    public static function linkClient(ClientProfile $client, ?string $code): bool
    {
        $by = $code ? TrainerProfile::where('trainer_code', Str::upper(trim($code)))->first() : null;
        if (! $by || $client->referred_by_trainer || $by->user_id === $client->user_id) {
            return false;
        }
        $client->forceFill(['referred_by_trainer' => $by->id])->save();
        self::traineeJoined($client->fresh());

        return true;
    }

    /** Award invitation points once the invited account has a verified email. */
    public static function joined(User $user): void
    {
        if ($user->role === 'trainer' && $user->trainer) {
            self::trainerJoined($user->trainer);
        }
        if ($user->role === 'client' && $user->client) {
            self::traineeJoined($user->client);
        }
    }

    /** Give any verified invitees who joined before their points were recorded. */
    public static function settleInvites(TrainerProfile $inviter): void
    {
        TrainerProfile::with('user')->where('referred_by_trainer', $inviter->id)->get()
            ->each(fn (TrainerProfile $trainer) => self::trainerJoined($trainer));
        ClientProfile::with('user')->where('referred_by_trainer', $inviter->id)->get()
            ->each(fn (ClientProfile $client) => self::traineeJoined($client));
    }

    public static function invitedCount(TrainerProfile $trainer): int
    {
        return TrainerProfile::where('referred_by_trainer', $trainer->id)->count()
            + ClientProfile::where('referred_by_trainer', $trainer->id)->count();
    }

    /** Points follow the role the invited person chose, once their email is verified. */
    public static function trainerJoined(TrainerProfile $trainer): void
    {
        $trainer->loadMissing('user');
        if (! $trainer->referred_by_trainer || ! $trainer->user?->hasVerifiedEmail()
            || ! ($by = TrainerProfile::find($trainer->referred_by_trainer))) {
            return;
        }
        if ($earned = self::award($by->id, "trainer-referral:{$trainer->id}", 'trainer_referral', 'A trainer you invited joined')) {
            Access::notify($by->user_id, "You earned $earned points: a trainer you invited joined", '/trainer/rewards');
        }
        self::award($trainer->id, "trainer-welcome:{$trainer->id}", 'trainer_welcome', 'Welcome bonus for joining by invitation');
    }

    public static function traineeJoined(ClientProfile $client): void
    {
        $client->loadMissing('user');
        if (! $client->referred_by_trainer || ! $client->user?->hasVerifiedEmail()
            || ! ($by = TrainerProfile::find($client->referred_by_trainer))) {
            return;
        }
        if ($earned = self::award($by->id, "trainer-trainee:{$client->id}", 'trainer_trainee', 'A trainee you invited joined')) {
            Access::notify($by->user_id, "You earned $earned points: a trainee you invited joined", '/trainer/rewards');
        }
    }

    /** Kept so a later payment still records points if verification was missed. */
    public static function trainerPaid(TrainerProfile $trainer): void
    {
        self::trainerJoined($trainer);
    }
}
