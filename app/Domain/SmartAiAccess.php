<?php

namespace App\Domain;

use App\Models\ClientProfile;
use App\Models\PlatformSetting;
use App\Models\SmartAiNote;
use App\Models\SmartAiSubscription;
use Illuminate\Support\Carbon;

/** First-month trial and paid Smart AI access, with per-tool monthly limits. */
class SmartAiAccess
{
    public const PAID_MONTHLY_LIMIT = 150;

    public const PLAN_TYPES = ['schedule', 'mealplan', 'workout', 'diet'];

    public const DEFAULTS = [
        'trial_days' => 30,
        'free_photo_limit' => 30,
        'free_plan_limit' => 1,
        'free_progress_limit' => 1,
        'paid_photo_limit' => 90,
        'paid_plan_limit' => 8,
        'paid_progress_limit' => 4,
    ];

    public function __construct(
        public readonly ClientProfile $client,
        public readonly ?Carbon $paidUntil,
        public readonly Carbon $trialUntil,
        public readonly string $tier,
        public readonly array $limits,
        public readonly array $used,
        public readonly int $usedTotal,
    ) {}

    public static function for(ClientProfile $client): self
    {
        $client->loadMissing('user');
        $paidUntil = SmartAiSubscription::activeUntil($client->id);
        $started = $client->user?->created_at ?? $client->created_at ?? now();
        $trialUntil = Carbon::parse($started)->addDays(self::setting('trial_days'));
        $tier = $paidUntil ? 'paid' : ($trialUntil->isFuture() ? 'trial' : 'none');
        $counts = SmartAiNote::where('client_id', $client->id)->where('created_at', '>=', now()->startOfMonth())
            ->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type');
        $used = [
            'photo' => (int) ($counts['food'] ?? 0),
            'plan' => (int) collect(self::PLAN_TYPES)->sum(fn ($type) => (int) ($counts[$type] ?? 0)),
            'progress' => (int) ($counts['progress'] ?? 0),
            'coach' => (int) ($counts['coach'] ?? 0),
        ];

        return new self($client, $paidUntil, $trialUntil, $tier, self::limitsFor($tier), $used, (int) $counts->sum());
    }

    public static function settings(): array
    {
        return collect(self::DEFAULTS)->mapWithKeys(fn ($default, $key) => [$key => self::setting($key)])->all();
    }

    public static function setting(string $key): int
    {
        $value = PlatformSetting::where('key', "smart_ai.$key")->value('value');

        return $value === null || $value === '' ? self::DEFAULTS[$key] : max(0, (int) $value);
    }

    public function canUse(): bool
    {
        return $this->tier !== 'none';
    }

    public function bucket(string $type): string
    {
        return match ($type) {
            'food' => 'photo',
            'progress' => 'progress',
            'coach' => 'coach',
            default => 'plan',
        };
    }

    public function allows(string $type): bool
    {
        if (! $this->canUse()) {
            return false;
        }

        return $this->bucket($type) !== 'coach' || $this->tier === 'paid';
    }

    public function remaining(string $bucket): int
    {
        return max(0, ($this->limits[$bucket] ?? 0) - ($this->used[$bucket] ?? 0));
    }

    public function blockedMessage(string $type): ?array
    {
        if (! $this->canUse()) {
            return [403, $this->trialUntil->isPast()
                ? 'Your free Smart AI month has ended. Subscribe to continue.'
                : 'Subscribe to Smart AI to use this.'];
        }
        if (! $this->allows($type)) {
            return [403, 'Ask AI is included with the paid Smart AI plan.'];
        }
        $bucket = $this->bucket($type);
        if ($this->remaining($bucket) < 1) {
            return [429, match ($bucket) {
                'photo' => 'You have used all photo calorie scans for this month.',
                'plan' => 'You have used this month\'s AI plan allowance.',
                'progress' => 'You have used this month\'s AI progress analysis.',
                default => 'You have used all AI requests for this month.',
            }];
        }
        if ($this->tier === 'paid' && $this->usedTotal >= self::PAID_MONTHLY_LIMIT) {
            return [429, 'You have used all AI requests for this month.'];
        }

        return null;
    }

    public function payload(): array
    {
        $quotas = [];
        foreach (['photo', 'plan', 'progress', 'coach'] as $bucket) {
            $limit = (int) ($this->limits[$bucket] ?? 0);
            $used = (int) ($this->used[$bucket] ?? 0);
            $quotas[$bucket] = ['used' => $used, 'limit' => $limit, 'remaining' => max(0, $limit - $used)];
        }

        return [
            'access' => $this->tier,
            'can_use' => $this->canUse(),
            'trial_until' => $this->trialUntil,
            'active_until' => $this->paidUntil,
            'quotas' => $quotas,
            'used' => $this->usedTotal,
            'limit' => $this->tier === 'paid' ? self::PAID_MONTHLY_LIMIT : array_sum($this->limits),
        ];
    }

    private static function limitsFor(string $tier): array
    {
        if ($tier === 'paid') {
            return [
                'photo' => self::setting('paid_photo_limit'),
                'plan' => self::setting('paid_plan_limit'),
                'progress' => self::setting('paid_progress_limit'),
                'coach' => self::PAID_MONTHLY_LIMIT,
            ];
        }
        if ($tier === 'trial') {
            return [
                'photo' => self::setting('free_photo_limit'),
                'plan' => self::setting('free_plan_limit'),
                'progress' => self::setting('free_progress_limit'),
                'coach' => 0,
            ];
        }

        return ['photo' => 0, 'plan' => 0, 'progress' => 0, 'coach' => 0];
    }
}
