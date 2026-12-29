<?php

namespace App\Domain;

use App\Models\ClientProfile;
use App\Models\Exercise;
use App\Models\Workout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PersonalTraining
{
    public static function catalog()
    {
        return Exercise::whereNull('trainer_id')->where('status', 'published');
    }

    public static function rules(): array
    {
        return [
            'days' => 'required|array|min:1|max:28',
            'days.*.title' => 'required|string|max:120',
            'days.*.scheduled_date' => 'required|date_format:Y-m-d',
            'days.*.reminder_time' => 'nullable|date_format:H:i',
            'days.*.exercises' => 'required|array|min:1|max:20',
            'days.*.exercises.*.exercise_id' => 'nullable|string|max:64',
            'days.*.exercises.*.custom_name' => 'nullable|string|max:120',
            'days.*.exercises.*.tracking_type' => 'nullable|in:strength,time,distance',
            'days.*.exercises.*.equipment' => 'nullable|string|max:60',
            'days.*.exercises.*.sets' => 'required|integer|between:1,12',
            'days.*.exercises.*.reps' => 'nullable|integer|between:1,1000',
            'days.*.exercises.*.load' => 'nullable|numeric|between:0,1000',
            'days.*.exercises.*.duration_seconds' => 'nullable|integer|between:1,36000',
            'days.*.exercises.*.distance_meters' => 'nullable|integer|between:1,500000',
            'days.*.exercises.*.rest_seconds' => 'nullable|integer|between:0,900',
            'days.*.exercises.*.notes' => 'nullable|string|max:500',
            'days.*.exercises.*.set_targets' => 'nullable|array|max:12',
            'days.*.exercises.*.set_targets.*.reps' => 'nullable|integer|between:1,1000',
            'days.*.exercises.*.set_targets.*.load' => 'nullable|numeric|between:0,1000',
            'days.*.exercises.*.set_targets.*.duration_seconds' => 'nullable|integer|between:1,36000',
            'days.*.exercises.*.set_targets.*.distance_meters' => 'nullable|integer|between:1,500000',
        ];
    }

    public static function prepare(ClientProfile $client, array $input): array
    {
        $days = Validator::make($input, self::rules())->validate()['days'];
        $rows = collect($days)->pluck('exercises')->collapse();
        $ids = $rows->filter(fn ($row) => empty($row['custom_name']))->pluck('exercise_id')->filter()->unique();
        $catalog = self::catalog()->whereIn('id', $ids)->get()->keyBy('id');
        abort_unless($catalog->count() === $ids->count(), 422, 'A selected exercise is unavailable.');
        $today = now($client->timezone);

        return array_map(function ($day) use ($client, $catalog, $today) {
            $date = Carbon::parse($day['scheduled_date'], $client->timezone);
            abort_if($date->lt($today->copy()->subDays(365)->startOfDay()) || $date->gt($today->copy()->addDays(365)->endOfDay()), 422, 'Choose a date within one year.');
            $day['exercises'] = array_map(function ($row) use ($client, $catalog) {
                $custom = trim($row['custom_name'] ?? '');
                if ($custom !== '') {
                    $type = $row['tracking_type'] ?? 'strength';
                    $id = 'custom:'.substr(hash('sha256', $client->id.'|'.mb_strtolower($custom).'|'.$type), 0, 48);
                    abort_if(! empty($row['exercise_id']) && $row['exercise_id'] !== $id, 422, 'Choose a library exercise or enter a custom name.');
                    $spec = ['name' => $custom, 'custom_name' => $custom, 'tracking_type' => $type, 'equipment' => $row['equipment'] ?? null, 'exercise_id' => $id, 'muscle' => null];
                } else {
                    $item = $catalog->get($row['exercise_id'] ?? null);
                    abort_unless($item, 422, 'Choose a library exercise or enter a custom name.');
                    $type = $item->tracking_type;
                    $spec = $item->only(['name', 'tracking_type', 'instructions', 'media_url', 'equipment']) + ['exercise_id' => $item->id, 'muscle' => $item->muscle_group];
                }
                $target = match ($type) {
                    'strength' => ['reps' => (string) ($row['reps'] ?? 10), 'load' => $row['load'] ?? null, 'load_unit' => $client->weight_unit],
                    'time' => ['duration_seconds' => $row['duration_seconds'] ?? 60],
                    'distance' => ['distance_meters' => $row['distance_meters'] ?? 100],
                };

                return Coaching::syncSetTargets($spec + $target + [
                    'sets' => (int) $row['sets'], 'set_targets' => $row['set_targets'] ?? null,
                    'rest_seconds' => (int) ($row['rest_seconds'] ?? 60), 'notes' => $row['notes'] ?? null,
                ]);
            }, $day['exercises']);

            return ['title' => $day['title'], 'scheduled_date' => $day['scheduled_date'], 'reminder_time' => $day['reminder_time'] ?? null, 'exercises' => $day['exercises']];
        }, $days);
    }

    public static function create(ClientProfile $client, array $days, string $source = 'self'): array
    {
        return DB::transaction(function () use ($client, $days, $source) {
            ClientProfile::whereKey($client->id)->lockForUpdate()->firstOrFail();

            return array_map(fn ($day) => Workout::create([
                'client_id' => $client->id, 'assignment_id' => null, 'relationship_id' => null,
                'sequence_index' => 0, 'source' => $source,
            ] + $day), $days);
        });
    }
}
