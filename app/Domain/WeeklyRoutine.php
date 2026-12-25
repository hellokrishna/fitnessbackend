<?php

namespace App\Domain;

use App\Models\ClientProfile;
use App\Models\PersonalRoutine;
use App\Models\Workout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class WeeklyRoutine
{
    public static function prepare(ClientProfile $client, array $input, string $start): array
    {
        $shape = Validator::make($input, [
            'days' => 'required|array|min:1|max:7',
            'days.*.offset' => 'required|integer|between:0,6|distinct',
            'days.*.title' => 'required|string|max:120',
            'days.*.exercises' => 'required|array|min:1|max:20',
            'days.*.reminder_time' => 'nullable|date_format:H:i',
        ])->validate()['days'];
        $dates = array_map(fn ($d) => [
            'title' => $d['title'], 'scheduled_date' => Carbon::parse($start)->addDays($d['offset'])->toDateString(),
            'exercises' => $d['exercises'], 'reminder_time' => $d['reminder_time'] ?? null,
        ], $shape);
        $days = PersonalTraining::prepare($client, ['days' => $dates]);

        return array_map(function ($day, $key) use ($shape) {
            unset($day['scheduled_date']);

            return $day + ['offset' => (int) $shape[$key]['offset']];
        }, $days, array_keys($days));
    }

    public static function schedule(ClientProfile $client, PersonalRoutine $routine, string $start, int $weeks): array
    {
        return DB::transaction(function () use ($client, $routine, $start, $weeks) {
            ClientProfile::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $routine = PersonalRoutine::where('client_id', $client->id)->where('archived', false)->lockForUpdate()->findOrFail($routine->id);
            $canonical = self::prepare($client, ['days' => $routine->days], $start);
            $dates = [];
            foreach (range(0, $weeks - 1) as $week) {
                foreach ($canonical as $day) {
                    $date = Carbon::parse($start)->addDays($week * 7 + $day['offset'])->toDateString();
                    abort_if($date < now($client->timezone)->toDateString() || $date > now($client->timezone)->addYear()->toDateString(), 422, 'Choose a routine within the next year.');
                    unset($day['offset']);
                    $dates[$date] = $day + ['scheduled_date' => $date];
                }
            }
            $already = Workout::where('routine_id', $routine->id)->whereIn('scheduled_date', array_keys($dates))->pluck('scheduled_date')->map(fn ($date) => Carbon::parse($date)->toDateString())->all();
            $created = [];
            foreach ($dates as $date => $day) {
                if (in_array($date, $already, true)) {
                    continue;
                }
                $created[] = Workout::create([
                    'client_id' => $client->id, 'assignment_id' => null, 'relationship_id' => null,
                    'routine_id' => $routine->id, 'sequence_index' => 0, 'source' => 'self',
                ] + $day);
            }

            return ['created' => count($created), 'existing' => count($already), 'workouts' => $created];
        });
    }
}
