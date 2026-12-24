<?php

namespace App\Domain;

use App\Domain\Account\Notifier;
use App\Models\AuditEvent;
use App\Models\ClientProfile;
use App\Models\Notice;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Tenancy rules: scope is always derived from the signed-in user, never from posted owner IDs. */
class Access
{
    public static function commercialState(TrainerProfile $trainer): string
    {
        $sub = TrainerSubscription::where('trainer_id', $trainer->id)->whereIn('state', ['active', 'trial'])->orderByDesc('ends_at')->first();
        if (! $sub) {
            return $trainer->commercial_state === 'cancelled' ? 'cancelled' : 'pending_payment';
        }
        if ($sub->ends_at->isFuture()) {
            return $sub->state;
        }

        return $sub->ends_at->copy()->addDays($sub->terms['grace_days'] ?? 0)->isFuture() ? 'grace' : 'expired';
    }

    public static function operational(TrainerProfile $trainer): bool
    {
        return $trainer->review_state === 'approved'
            && $trainer->user->status === 'active'
            && in_array(self::commercialState($trainer), ['trial', 'active', 'grace'], true)
            && ! Commissions::overdue($trainer);
    }

    public static function trainer(User $user, bool $operational = true): TrainerProfile
    {
        $trainer = $user->trainer;
        abort_unless($user->role === 'trainer' && $trainer, 403);
        abort_if($operational && ! self::operational($trainer), 403, 'Your trainer account is not active yet. Check approval and billing.');

        return $trainer;
    }

    public static function client(User $user): ClientProfile
    {
        abort_unless($user->role === 'client' && $user->client, 403);

        return $user->client;
    }

    /**
     * A relationship the user belongs to, else 404 so IDs cannot be probed.
     * Trainers only reach client records while the relationship is active.
     */
    public static function relationship(User $user, string $id, bool $mustBeActive = false): Relationship
    {
        $query = Relationship::whereKey($id);
        if ($user->role === 'trainer') {
            $query->where('trainer_id', self::trainer($user)->id)->where('status', 'active');
        } else {
            $query->where('client_id', self::client($user)->id);
        }
        $rel = $query->firstOrFail();
        abort_if($mustBeActive && $rel->status !== 'active', 409, 'This trainer connection is not active.');

        return $rel;
    }

    public static function audit(?User $actor, string $action, $subject = null, array $meta = []): void
    {
        AuditEvent::create([
            'actor_id' => $actor?->id, 'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(), 'meta' => $meta,
        ]);
    }

    /** In-app notice, then fan-out to email, push and SMS once the surrounding transaction has committed. */
    public static function notify(int $userId, string $title, ?string $link = null, bool $essential = false, bool $email = true): void
    {
        $notice = Notice::create(['user_id' => $userId, 'title' => $title, 'link' => $link]);
        DB::afterCommit(function () use ($notice, $essential, $email) {
            try {
                app(Notifier::class)->dispatch($notice, $essential, $email);
            } catch (\Throwable $e) {
                report($e); // a delivery problem must never undo the action that caused the notice
            }
        });
    }

    /** Something the Super Admin should know about; sent by email as well, whatever the plan switches say. */
    public static function notifyAdmins(string $title, string $link): void
    {
        foreach (User::where('role', 'super_admin')->where('status', 'active')->pluck('id') as $admin) {
            self::notify($admin, $title, $link, essential: true);
        }
    }

    public static function number(string $prefix): string
    {
        return $prefix.'-'.now()->format('Ymd').'-'.Str::upper(Str::random(8));
    }
}
