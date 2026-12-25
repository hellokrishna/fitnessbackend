<?php

namespace App\Domain;

use App\Models\Measurement;
use App\Models\Workout;
use Illuminate\Support\Carbon;

class WorkoutTiming
{
    // Compendium 2024: general bodyweight 3.0; varied resistance 3.5; gym/weight training combined 5.0.
    public const MET = ['bodyweight' => 3.0, 'resistance' => 3.5, 'mixed_gym' => 5.0];

    public static function elapsed(Workout $workout, ?Carbon $at = null): int
    {
        if ($workout->session_seconds !== null) {
            return (int) $workout->session_seconds;
        }
        if (! $workout->started_at) {
            return 0;
        }
        $end = $workout->paused_at ?? $workout->completed_at ?? $at ?? now();

        return max(0, (int) $workout->started_at->diffInSeconds($end, false) - (int) $workout->paused_seconds);
    }

    public static function currentRest(Workout $workout, ?Carbon $at = null): int
    {
        if (! $workout->rest_started_at) {
            return 0;
        }

        return min((int) $workout->rest_target_seconds, max(0, (int) $workout->rest_started_at->diffInSeconds($at ?? now(), false)));
    }

    public static function endRest(Workout $workout, ?Carbon $at = null): void
    {
        if ($workout->rest_started_at) {
            $workout->fill(['rest_seconds_total' => (int) $workout->rest_seconds_total + self::currentRest($workout, $at),
                'rest_started_at' => null, 'rest_target_seconds' => 0]);
        }
    }

    public static function afterSet(Workout $workout, int $target, Carbon $performedAt): void
    {
        // Old offline logs contribute completed sets, but do not rewind or restart a live countdown.
        if ($performedAt->lt(now()->subSeconds(120)) || ($workout->rest_started_at && $performedAt->lt($workout->rest_started_at))) {
            return;
        }
        self::endRest($workout, $performedAt);
        if ($target > 0) {
            $workout->fill(['rest_started_at' => $performedAt, 'rest_target_seconds' => min(900, $target)]);
        }
    }

    public static function pause(Workout $workout): void
    {
        if (! $workout->paused_at) {
            self::endRest($workout);
            $workout->paused_at = now();
        }
    }

    public static function resume(Workout $workout): void
    {
        if ($workout->paused_at) {
            $workout->paused_seconds = (int) $workout->paused_seconds + max(0, (int) $workout->paused_at->diffInSeconds(now(), false));
            $workout->paused_at = null;
        }
    }

    public static function finish(Workout $workout, ?string $mode, ?int $reported): void
    {
        self::endRest($workout);
        $seconds = self::elapsed($workout);
        self::resume($workout);
        $workout->session_seconds = $seconds;
        if ($mode === 'reported' && $reported !== null) {
            $workout->fill(['energy_kcal' => $reported, 'energy_source' => 'reported']);
        } elseif (isset(self::MET[$mode ?? '']) && $seconds > 0 && $seconds <= 4 * 3600) {
            // The most recent valid body weight at session completion. Do not infer a weight.
            $weight = Measurement::where('client_id', $workout->client_id)->whereIn('metric', ['Body weight', 'weight', 'Weight'])
                ->whereIn('unit', ['kg', 'lb'])->where('value', '>', 0)
                ->whereDate('measured_on', '<=', now($workout->client->timezone)->toDateString())
                ->orderByDesc('measured_on')->orderByDesc('id')->first();
            if ($weight) {
                $kg = (float) $weight->value * ($weight->unit === 'lb' ? 0.45359237 : 1);
                if ($kg >= 20 && $kg <= 350) {
                    $met = self::MET[$mode];
                    // Gross session energy estimate: MET × 3.5 × kg / 200 × minutes. Session includes ordinary rests.
                    $workout->fill(['energy_kcal' => (int) round($met * 3.5 * $kg / 200 * ($seconds / 60)),
                        'energy_source' => 'estimated_'.$mode, 'energy_weight_kg' => round($kg, 2), 'energy_met' => $met]);
                }
            }
        }
    }
}
