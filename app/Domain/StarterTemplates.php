<?php

namespace App\Domain;

use App\Models\Exercise;
use App\Models\MealTemplate;
use App\Models\Program;
use App\Models\TrainerProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Ready-made plans. Using one makes the trainer's own copy, which they can edit like any other. */
class StarterTemplates
{
    // key => name, description, weekday offsets, sessions as [title, [[exercise, sets, reps or seconds]]]
    private const WORKOUTS = [
        'full-body' => ['Full body, 3 days a week', 'Beginner friendly. 4 weeks.', [0, 2, 4], [
            ['Full body A', [['Goblet squat', 3, '10-12'], ['Push-up', 3, '8-12'], ['Seated cable row', 3, '10-12'], ['Plank', 3, 30]]],
            ['Full body B', [['Leg press', 3, '10-12'], ['Overhead press', 3, '8-10'], ['Lat pulldown', 3, '10-12'], ['Plank', 3, 30]]],
        ]],
        'push-pull-legs' => ['Push, pull, legs', 'Intermediate muscle building. 4 weeks.', [0, 2, 4], [
            ['Push', [['Bench press', 4, '6-10'], ['Overhead press', 3, '8-10'], ['Push-up', 3, '10-15']]],
            ['Pull', [['Lat pulldown', 4, '8-12'], ['Seated cable row', 3, '8-12'], ['Romanian deadlift', 3, '8-10']]],
            ['Legs', [['Back squat', 4, '6-10'], ['Leg press', 3, '10-12'], ['Plank', 3, 45]]],
        ]],
        'fat-loss' => ['Fat loss circuit, 4 days a week', 'Strength plus cardio. 4 weeks.', [0, 1, 3, 4], [
            ['Strength circuit', [['Goblet squat', 3, '12-15'], ['Push-up', 3, '10-15'], ['Seated cable row', 3, '12-15']]],
            ['Cardio and core', [['Treadmill walk', 1, 1800], ['Plank', 3, 30], ['Hip flexor stretch', 2, 45]]],
        ]],
    ];

    // key => name, description, [meal => general guidance]
    private const DIETS = [
        'balanced' => ['Balanced eating', 'Everyday healthy habits.', [
            'Breakfast' => 'A protein food, a whole grain and a fruit.',
            'Lunch' => 'Half the plate vegetables, a quarter protein, a quarter rice, roti or other grain.',
            'Snack' => 'Fruit, curd or a small handful of nuts.',
            'Dinner' => 'Vegetables and protein, with a smaller serving of grain.',
        ]],
        'fat-loss' => ['Fat loss basics', 'Filling meals with fewer extras.', [
            'Breakfast' => 'Eggs, curd or sprouts with fruit.',
            'Lunch' => 'Plenty of vegetables and dal or lean protein, with a measured serving of grain.',
            'Snack' => 'Roasted chana or fruit in place of fried snacks and sweet drinks.',
            'Dinner' => 'A light meal of vegetables and protein, finished a few hours before sleep.',
        ]],
        'muscle-gain' => ['Muscle gain basics', 'Regular protein through the day.', [
            'Breakfast' => 'Oats or roti with eggs, paneer or milk.',
            'Lunch' => 'Rice or roti, dal, a protein portion and vegetables.',
            'Snack' => 'A banana with milk or curd around training.',
            'Dinner' => 'A protein portion, grain and vegetables.',
        ]],
    ];

    public static function all(): array
    {
        $seeded = DB::table('catalog_seeds')->pluck('item_id', 'key');
        $list = fn (array $set, string $type, array $covers) => collect($set)->map(fn ($s, $key) => ['key' => $key, 'name' => $s[0], 'description' => $s[1],
            'image_url' => ($id = $seeded->get("$type:{$covers[$key]}")) ? "/api/v1/public/catalog/$type/$id" : null])->values()->all();

        return [
            'workouts' => $list(self::WORKOUTS, 'exercises', ['full-body' => 'goblet-squat', 'push-pull-legs' => 'bench-press', 'fat-loss' => 'treadmill-walk']),
            'diets' => $list(self::DIETS, 'foods', ['balanced' => 'vegetable-curry', 'fat-loss' => 'green-salad', 'muscle-gain' => 'chicken-breast']),
        ];
    }

    public static function program(TrainerProfile $trainer, string $key): Program
    {
        [$name, $description, $weekdays, $sessions] = self::WORKOUTS[$key] ?? abort(422, 'Unknown template.');
        // A copy the trainer already has is reused, with their edits.
        if ($existing = Program::where('trainer_id', $trainer->id)->where('name', $name)->first()) {
            return $existing;
        }
        $catalog = Exercise::whereNull('trainer_id')->where('status', 'published')->get()->keyBy('name');
        // A seeded exercise is still found after an administrator renames it.
        $seeded = DB::table('catalog_seeds')->pluck('item_id', 'key');
        $byId = $catalog->keyBy('id');
        $days = [];
        foreach (range(0, 3) as $week) {
            foreach ($weekdays as $i => $weekday) {
                [$title, $list] = $sessions[($week * count($weekdays) + $i) % count($sessions)];
                $exercises = [];
                foreach ($list as [$exercise, $sets, $target]) {
                    if (! $item = $byId->get($seeded->get('exercises:'.Str::slug($exercise)) ?? '') ?? $catalog->get($exercise)) {
                        continue;
                    }
                    $exercises[] = [
                        'exercise_id' => $item->id, 'sets' => $sets, 'muscle' => $item->muscle_group, 'phase' => 'main', 'rest_seconds' => 60,
                        'load_unit' => 'kg',
                    ] + ($item->tracking_type === 'time' ? ['duration_seconds' => (int) $target] : ['reps' => (string) $target])
                        + $item->only(['name', 'tracking_type', 'instructions', 'media_url', 'equipment']);
                }
                if ($exercises) {
                    $days[] = ['title' => $title, 'day_offset' => $week * 7 + $weekday, 'exercises' => $exercises, 'meals' => []];
                }
            }
        }
        abort_if(! $days, 422, 'The exercises for this template are not in the catalog.');

        return Program::create(['trainer_id' => $trainer->id, 'name' => $name, 'description' => $description, 'progression' => 'calendar', 'days' => $days])->refresh();
    }

    public static function diet(TrainerProfile $trainer, string $key): MealTemplate
    {
        [$name, $description, $meals] = self::DIETS[$key] ?? abort(422, 'Unknown template.');

        return MealTemplate::where('trainer_id', $trainer->id)->where('name', $name)->first() ?? MealTemplate::create([
            'trainer_id' => $trainer->id, 'name' => $name, 'description' => $description,
            'sections' => collect($meals)->map(fn ($guidance, $title) => ['title' => $title, 'guidance' => $guidance, 'food_ids' => [], 'foods' => []])->values()->all(),
        ]);
    }
}