<?php

namespace App\Domain\Account;

use App\Domain\Entitlements\FeatureEvaluator;
use App\Models\AccountSecurity;
use App\Models\Feature;
use App\Models\Notice;
use App\Models\NoticeDelivery;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\Relationship;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/**
 * Fans an in-app notice out to email, web push and SMS (spec §12.2). The in-app notice always exists;
 * every other channel is recorded in notice_deliveries with retry and de-duplication.
 */
class Notifier
{
    public const MAX_ATTEMPTS = 3;

    private const KEYS = ['email' => 'communication.email', 'push' => 'notifications.push', 'sms' => 'notifications.sms'];

    public function __construct(private FeatureEvaluator $features, private SmsSender $sms, private PushSender $push) {}

    /** The log mailer only writes to a file, so it does not count as email delivery. */
    public static function mailConfigured(): bool
    {
        return ! in_array(config('mail.default'), ['log', null, ''], true);
    }

    public function featureOn(User $user, string $key): bool
    {
        if ($user->role === 'super_admin') {
            $needs = config("providers.requires.$key");

            return Feature::where('key', $key)->where('released', true)->where('global_enabled', true)->exists() && (! $needs || config($needs));
        }
        $trainer = $user->role === 'trainer'
            ? $user->trainer
            : Relationship::with('trainer')->where('client_id', $user->client?->id)->where('status', 'active')->first()?->trainer;

        return $trainer !== null && $this->features->decide($trainer, $key)['enabled'];
    }

    public function preferences(User $user): NotificationPreference
    {
        return NotificationPreference::where('user_id', $user->id)->first() ?? new NotificationPreference([
            'user_id' => $user->id, 'email' => true, 'push' => true, 'sms' => false, 'quiet_start' => null, 'quiet_end' => null,
            'timezone' => $user->client?->timezone ?? $user->trainer?->timezone ?? 'Asia/Kathmandu',
        ]);
    }

    private function eligible(User $user, string $channel, NotificationPreference $prefs, bool $essential): bool
    {
        if ($user->status === 'closed') {
            return false;
        }
        // Essential account and security notices always go by email.
        if ($channel === 'email' && $essential) {
            return self::mailConfigured();
        }
        if (! $prefs->{$channel} || ! $this->featureOn($user, self::KEYS[$channel])) {
            return false;
        }

        return match ($channel) {
            'email' => self::mailConfigured(),
            'push' => $this->push->configured() && PushSubscription::where('user_id', $user->id)->exists(),
            'sms' => $this->sms->configured() && $this->verifiedPhone($user) !== null,
        };
    }

    private function verifiedPhone(User $user): ?string
    {
        $verified = AccountSecurity::where('user_id', $user->id)->value('verified_phone');

        return $verified && $verified === $user->phone ? $verified : null;
    }

    /** When quiet hours are running, the time they end; otherwise null. */
    public static function quietUntil(NotificationPreference $prefs, ?Carbon $now = null): ?Carbon
    {
        if (! $prefs->quiet_start || ! $prefs->quiet_end || $prefs->quiet_start === $prefs->quiet_end) {
            return null;
        }
        $local = ($now ?? now())->copy()->setTimezone($prefs->timezone);
        $time = $local->format('H:i');
        [$start, $end] = [$prefs->quiet_start, $prefs->quiet_end];
        $quiet = $start < $end ? ($time >= $start && $time < $end) : ($time >= $start || $time < $end);
        if (! $quiet) {
            return null;
        }
        $until = $local->copy()->setTimeFromTimeString($end);
        if ($until->lessThanOrEqualTo($local)) {
            $until->addDay();
        }

        return $until->utc();
    }

    public function dispatch(Notice $notice, bool $essential = false): void
    {
        $user = User::find($notice->user_id);
        if (! $user) {
            return;
        }
        $prefs = $this->preferences($user);
        $created = false;
        foreach (array_keys(self::KEYS) as $channel) {
            if (! $this->eligible($user, $channel, $prefs, $essential)) {
                continue;
            }
            // The same event for the same person and channel within a minute is sent once.
            $dedupe = sha1("{$user->id}|$channel|{$notice->title}|{$notice->link}|".intdiv(now()->getTimestamp(), 60));
            $created = NoticeDelivery::firstOrCreate(['dedupe_key' => $dedupe], [
                'notice_id' => $notice->id, 'user_id' => $user->id, 'channel' => $channel, 'essential' => $essential,
                'next_attempt_at' => $essential ? null : self::quietUntil($prefs),
            ])->wasRecentlyCreated || $created;
        }
        if ($created) {
            // Send after the response; anything not sent here is picked up by nexis:deliver-notices.
            app()->terminating(fn () => $this->process($notice->id));
        }
    }

    public function process(?string $noticeId = null): int
    {
        NoticeDelivery::where('status', 'sending')->where('updated_at', '<', now()->subMinutes(10))->update(['status' => 'pending']);

        $due = NoticeDelivery::where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->when($noticeId, fn ($q) => $q->where('notice_id', $noticeId))
            ->orderBy('created_at')->limit(200)->get();
        $sent = 0;
        foreach ($due as $delivery) {
            // Claim the row so two workers cannot send it twice.
            if (NoticeDelivery::whereKey($delivery->id)->where('status', 'pending')->update(['status' => 'sending', 'updated_at' => now()]) !== 1) {
                continue;
            }
            $sent += $this->deliver($delivery->refresh()) ? 1 : 0;
        }

        return $sent;
    }

    private function deliver(NoticeDelivery $delivery): bool
    {
        $notice = Notice::find($delivery->notice_id);
        $user = User::find($delivery->user_id);
        $prefs = $user ? $this->preferences($user) : null;
        // Re-checked at send time: a feature, preference or provider may have changed while queued.
        if (! $notice || ! $user || ! $this->eligible($user, $delivery->channel, $prefs, $delivery->essential)) {
            $delivery->update(['status' => 'skipped', 'last_error' => 'No longer eligible for this channel']);

            return false;
        }
        if (! $delivery->essential && ($until = self::quietUntil($prefs))) {
            $delivery->update(['status' => 'pending', 'next_attempt_at' => $until]);

            return false;
        }

        $url = config('nexis.frontend_url').($notice->link ?? '/');
        try {
            if ($delivery->channel === 'email') {
                Mail::raw("{$notice->title}\n\nOpen Nexis to view it: $url\n\nYou can change notification settings on your account page.",
                    fn ($m) => $m->to($user->email)->subject('Nexis: '.$notice->title));
            } elseif ($delivery->channel === 'sms') {
                // Deliberately generic: texts appear on lock screens.
                $this->sms->send($user->phone, "Nexis: you have a new update. Sign in to view it: $url");
            } else {
                $delivered = 0;
                foreach (PushSubscription::where('user_id', $user->id)->get() as $subscription) {
                    $delivered += $this->push->send($subscription, [
                        'title' => 'Nexis Trainer', 'body' => 'You have a new update.', 'url' => $notice->link ?? '/', 'tag' => $notice->id,
                    ]) ? 1 : 0;
                }
                if ($delivered === 0) {
                    $delivery->update(['status' => 'skipped', 'last_error' => 'Subscription expired']);

                    return false;
                }
            }
        } catch (\Throwable $e) {
            $attempts = $delivery->attempts + 1;
            $delivery->update([
                'status' => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending', 'attempts' => $attempts,
                'next_attempt_at' => now()->addMinutes([1, 5, 30][min($attempts, 3) - 1]),
                // Provider responses can echo request data, so only the error type is stored.
                'last_error' => class_basename($e).($e->getCode() ? " ({$e->getCode()})" : ''),
            ]);

            return false;
        }
        $delivery->update(['status' => 'sent', 'attempts' => $delivery->attempts + 1, 'sent_at' => now(), 'last_error' => null]);

        return true;
    }
}
