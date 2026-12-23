<?php

namespace App\Domain\Ai;

use App\Models\AiQuota;
use App\Models\AiRequest;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Monthly request quota per trainer. Trainer override > plan limit > admin default > config. */
class Quota
{
    public static function period(): string
    {
        return now()->utc()->format('Y-m');
    }

    public static function limit(TrainerProfile $trainer): int
    {
        $plan = TrainerSubscription::where('trainer_id', $trainer->id)->whereIn('state', ['active', 'trial'])->latest()->value('plan_id');
        foreach ([['trainer', $trainer->id], ['plan', $plan], ['default', '']] as [$scope, $id]) {
            if ($id !== null && ($row = AiQuota::where('scope', $scope)->where('scope_id', $id)->first())) {
                return $row->monthly_limit;
            }
        }

        return config('ai.default_monthly_quota');
    }

    public static function summary(TrainerProfile $trainer): array
    {
        $limit = self::limit($trainer);
        $used = (int) DB::table('ai_usage')->where('trainer_id', $trainer->id)->where('period', self::period())->value('used');

        return ['quota' => $limit, 'used' => $used, 'remaining' => max(0, $limit - $used),
            'reset_at' => now()->utc()->startOfMonth()->addMonth()->toIso8601String()];
    }

    /** Atomic: the counter row is locked, so parallel requests cannot exceed the limit. Call inside a transaction. */
    public static function reserve(TrainerProfile $trainer): string
    {
        $period = self::period();
        DB::table('ai_usage')->insertOrIgnore(['id' => (string) Str::ulid(), 'trainer_id' => $trainer->id, 'period' => $period,
            'used' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $row = DB::table('ai_usage')->where('trainer_id', $trainer->id)->where('period', $period)->lockForUpdate()->first();
        abort_if($row->used >= self::limit($trainer), 429, 'The monthly AI request limit has been reached. Manual tools keep working.');
        DB::table('ai_usage')->where('id', $row->id)->update(['used' => $row->used + 1, 'updated_at' => now()]);

        return $period;
    }

    public static function commit(AiRequest $request): void
    {
        AiRequest::whereKey($request->id)->where('quota_state', 'reserved')->update(['quota_state' => 'committed']);
    }

    /** Safe to call more than once: only the call that flips the state gives the unit back. */
    public static function release(AiRequest $request): void
    {
        DB::transaction(function () use ($request) {
            if (AiRequest::whereKey($request->id)->where('quota_state', 'reserved')->update(['quota_state' => 'released'])) {
                DB::table('ai_usage')->where('trainer_id', $request->trainer_id)->where('period', $request->quota_period)
                    ->where('used', '>', 0)->decrement('used');
            }
        });
    }
}
