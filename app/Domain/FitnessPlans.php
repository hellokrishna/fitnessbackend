<?php

namespace App\Domain;

use App\Models\ClientProfile;
use App\Models\FitnessPlanPurchase;
use App\Models\FitnessPlanRun;
use App\Models\PersonalMealPlan;
use App\Models\Workout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class FitnessPlans
{
    public const DAYS = 28;

    // A 7-day pattern is reusable across four weeks. Catalog data, not submitted names or nutrient totals, is authoritative.
    public static function prepare(array $input, ?ClientProfile $client = null): array
    {
        $personal = $client !== null;
        $client ??= new ClientProfile(['timezone' => 'UTC', 'weight_unit' => 'kg']);
        $data = Validator::make($input, [
            'workouts' => 'present|array|max:7',
            'meals' => 'present|array|max:28',
            'meals.*.offset' => 'required|integer|between:0,6',
            'meals.*.meal_type' => 'required|in:breakfast,lunch,dinner,snack,other',
            'meals.*.items' => 'required|array|min:1|max:15',
        ])->validate();
        abort_if(! $data['workouts'] && ! $data['meals'], 422, 'Add at least one workout or meal idea.');
        $start = now($client->timezone)->toDateString();
        $workouts = $data['workouts'] ? WeeklyRoutine::prepare($client, ['days' => $data['workouts']], $start) : [];
        // Templates never prescribe a fixed weight to another person. Individual sessions can be edited.
        foreach ($workouts as &$day) {
            foreach ($day['exercises'] as &$exercise) {
                if (! $personal && $exercise['tracking_type'] === 'strength') {
                    $exercise['load'] = null;
                }
            }
            unset($exercise);
        }
        unset($day);
        $seen = [];
        $meals = [];
        if ($data['meals']) {
            $dated = array_map(function ($meal) use ($start, &$seen) {
                $key = $meal['offset'].':'.$meal['meal_type'];
                abort_if(isset($seen[$key]), 422, 'Only one meal idea per day and meal type is allowed.');
                $seen[$key] = true;

                return ['planned_on' => Carbon::parse($start)->addDays($meal['offset'])->toDateString(), 'items' => $meal['items'], 'meal_type' => $meal['meal_type']];
            }, $data['meals']);
            $prepared = PersonalMeals::prepare($client, ['meals' => $dated]);
            foreach ($prepared as $i => $meal) {
                unset($meal['planned_on']);
                $meals[] = $meal + ['offset' => (int) $data['meals'][$i]['offset']];
            }
        }

        return ['workouts' => $workouts, 'meals' => $meals];
    }

    public static function summary(array $content): array
    {
        return [
            'kind' => $content['workouts'] && $content['meals'] ? 'combined' : ($content['workouts'] ? 'workout' : 'meal'),
            'workout_days' => count($content['workouts']),
            'meal_days' => count(array_unique(array_column($content['meals'], 'offset'))),
        ];
    }

    public static function activate(ClientProfile $client, string $id, string $start): array
    {
        $end = Carbon::parse($start)->addDays(self::DAYS - 1)->toDateString();
        abort_if($start < now($client->timezone)->toDateString() || $end > now($client->timezone)->addYear()->toDateString(), 422, 'Choose a start date within the next year.');

        return DB::transaction(function () use ($client, $id, $start, $end) {
            ClientProfile::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $purchase = FitnessPlanPurchase::where('client_id', $client->id)->where('status', 'owned')->lockForUpdate()->findOrFail($id);
            $existing = $purchase->runs()->where('starts_on', $start)->first();
            if ($existing) {
                return ['run' => $existing, 'retried' => true];
            }
            abort_if($purchase->runs()->where('starts_on', '<=', $end)->where('ends_on', '>=', $start)->exists(), 409, 'This plan already has a cycle overlapping these dates.');
            $content = $purchase->content;
            $workouts = [];
            $meals = [];
            for ($week = 0; $week < 4; $week++) {
                foreach ($content['workouts'] as $day) {
                    $date = Carbon::parse($start)->addDays($week * 7 + $day['offset'])->toDateString();
                    unset($day['offset']);
                    foreach ($day['exercises'] as &$exercise) {
                        if ($exercise['tracking_type'] === 'strength' && ($exercise['load'] ?? null) === null) {
                            $exercise['load_unit'] = $client->weight_unit;
                        }
                    }
                    unset($exercise);
                    $workouts[] = $day + ['scheduled_date' => $date];
                }
                foreach ($content['meals'] as $meal) {
                    $date = Carbon::parse($start)->addDays($week * 7 + $meal['offset'])->toDateString();
                    unset($meal['offset']);
                    $meals[] = $meal + ['planned_on' => $date];
                }
            }
            // Preserve any existing food plans; do not duplicate a meal slot when activating a package.
            $slots = PersonalMealPlan::where('client_id', $client->id)->whereBetween('planned_on', [$start, $end])->get(['planned_on', 'meal_type'])
                ->mapWithKeys(fn ($meal) => [$meal->planned_on->toDateString().':'.$meal->meal_type => true]);
            $meals = array_values(array_filter($meals, fn ($meal) => ! $slots->has($meal['planned_on'].':'.$meal['meal_type'])));
            $run = FitnessPlanRun::create(['purchase_id' => $purchase->id, 'client_id' => $client->id, 'starts_on' => $start, 'ends_on' => $end, 'workout_count' => count($workouts), 'meal_count' => count($meals)]);
            foreach ($workouts as $workout) {
                Workout::create(['client_id' => $client->id, 'assignment_id' => null, 'relationship_id' => null, 'fitness_plan_run_id' => $run->id, 'sequence_index' => 0, 'source' => 'self'] + $workout);
            }
            foreach ($meals as $meal) {
                PersonalMealPlan::create(['client_id' => $client->id, 'fitness_plan_run_id' => $run->id] + $meal);
            }

            return ['run' => $run, 'retried' => false, 'meal_slots_skipped' => count($content['meals']) * 4 - count($meals)];
        });
    }
}
