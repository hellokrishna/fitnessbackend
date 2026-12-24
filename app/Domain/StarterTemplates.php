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
    // key => name, description, weekday offsets, sessions as [title, [[exercise, sets, reps or seconds, load kg]]]
    private const WORKOUTS = [
        'full-body' => ['Full body, 3 days a week', 'Beginner friendly. 4 weeks.', [0, 2, 4], [
            ['Full body A', [['Goblet squat', 3, '10-12', 10], ['Push-up', 3, '8-12', null], ['Seated cable row', 3, '10-12', 20], ['Plank', 3, 30]]],
            ['Full body B', [['Leg press', 3, '10-12', 40], ['Overhead press', 3, '8-10', 10], ['Lat pulldown', 3, '10-12', 20], ['Plank', 3, 30]]],
        ]],
        'push-pull-legs' => ['Push, pull, legs', 'Intermediate muscle building. 4 weeks.', [0, 2, 4], [
            ['Push', [['Bench press', 4, '6-10', 20], ['Overhead press', 3, '8-10', 12.5], ['Push-up', 3, '10-15', null]]],
            ['Pull', [['Lat pulldown', 4, '8-12', 25], ['Seated cable row', 3, '8-12', 25], ['Romanian deadlift', 3, '8-10', 20]]],
            ['Legs', [['Back squat', 4, '6-10', 20], ['Leg press', 3, '10-12', 50], ['Plank', 3, 45]]],
        ]],
        'fat-loss' => ['Fat loss circuit, 4 days a week', 'Strength plus cardio. 4 weeks.', [0, 1, 3, 4], [
            ['Strength circuit', [['Goblet squat', 3, '12-15', 8], ['Push-up', 3, '10-15', null], ['Seated cable row', 3, '12-15', 15]]],
            ['Cardio and core', [['Treadmill walk', 1, 1800], ['Plank', 3, 30], ['Hip flexor stretch', 2, 45]]],
        ]],
        'machine-gym' => ['Machine gym circuit', 'Several exercises on gym machines. 4 weeks.', [0, 2, 4], [
            ['Machines A', [['Leg press', 3, '10-12', 40], ['Leg extension', 3, '12-15', 20], ['Lat pulldown', 3, '10-12', 25], ['Cable chest fly', 3, '12-15', 10]]],
            ['Machines B', [['Leg curl', 3, '10-12', 20], ['Seated cable row', 3, '10-12', 25], ['Triceps pushdown', 3, '12-15', 15], ['Plank', 3, 30]]],
        ]],
        'upper-lower' => ['Upper / lower, 4 days a week', 'Split training. 4 weeks.', [0, 1, 3, 4], [
            ['Upper', [['Bench press', 4, '6-10', 20], ['Seated cable row', 3, '8-12', 25], ['Overhead press', 3, '8-10', 12.5], ['Lat pulldown', 3, '10-12', 25]]],
            ['Lower', [['Back squat', 4, '6-10', 20], ['Romanian deadlift', 3, '8-10', 20], ['Dumbbell lunge', 3, '10-12', 10], ['Plank', 3, 30]]],
        ]],
        'home' => ['Home bodyweight', 'Minimal equipment. 4 weeks.', [0, 2, 4], [
            ['Home A', [['Goblet squat', 3, '12-15', 8], ['Push-up', 3, '8-12', null], ['Dumbbell row', 3, '10-12', 10], ['Plank', 3, 30]]],
            ['Home B', [['Dumbbell lunge', 3, '10-12', 8], ['Overhead press', 3, '8-12', 8], ['Biceps curl', 3, '10-12', 8], ['Hip flexor stretch', 2, 45]]],
        ]],
        'strength' => ['Strength basics', 'Heavier compound lifts. 4 weeks.', [0, 2, 4], [
            ['Squat day', [['Back squat', 5, '5', 40], ['Bench press', 5, '5', 30], ['Dumbbell row', 3, '8', 20]]],
            ['Hinge day', [['Deadlift', 4, '5', 50], ['Overhead press', 4, '6-8', 15], ['Pull-up', 3, '6-8', null]]],
        ]],
        'core-mobility' => ['Core and mobility', 'Short sessions for recovery days. 4 weeks.', [1, 3, 5], [
            ['Core', [['Plank', 3, 40], ['Crunch', 3, '12-15', null], ['Hip flexor stretch', 2, 45]]],
            ['Mobility', [['Hip flexor stretch', 2, 45], ['Treadmill walk', 1, 900], ['Plank', 2, 30]]],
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
        $image = fn (string $type, string $cover) => ($id = $seeded->get("$type:$cover")) ? "/api/v1/public/catalog/$type/$id" : null;
        $workoutCovers = [
            'full-body' => 'goblet-squat', 'push-pull-legs' => 'bench-press', 'fat-loss' => 'treadmill-walk',
            'machine-gym' => 'leg-press', 'upper-lower' => 'back-squat', 'home' => 'push-up',
            'strength' => 'deadlift', 'core-mobility' => 'plank',
        ];
        $dietCovers = ['balanced' => 'vegetable-curry', 'fat-loss' => 'green-salad', 'muscle-gain' => 'chicken-breast'];

        return [
            'workouts' => collect(self::WORKOUTS)->map(fn ($s, $key) => [
                'key' => $key, 'name' => $s[0], 'description' => $s[1],
                'image_url' => $image('exercises', $workoutCovers[$key]),
                'sessions' => collect($s[3])->map(fn ($session) => [
                    'title' => $session[0],
                    'exercises' => collect($session[1])->map(fn ($row) => [
                        'name' => $row[0], 'sets' => $row[1], 'target' => $row[2], 'load' => $row[3] ?? null,
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
            'diets' => collect(self::DIETS)->map(fn ($s, $key) => [
                'key' => $key, 'name' => $s[0], 'description' => $s[1],
                'image_url' => $image('foods', $dietCovers[$key]),
                'sections' => collect($s[2])->map(fn ($guidance, $title) => ['title' => $title, 'guidance' => $guidance])->values()->all(),
            ])->values()->all(),
        ];
    }

    public static function program(TrainerProfile $trainer, string $key): Program
    {
        [$name, $description, $weekdays, $sessions] = self::WORKOUTS[$key] ?? abort(422, 'Unknown template.');
        // A copy the trainer already has is reused, with their edits.
        if ($existing = Program::where('trainer_id', $trainer->id)->where('name', $name)->first()) {
            return self::fillMissingLoads($existing, $sessions);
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
                foreach ($list as $row) {
                    [$exercise, $sets, $target] = $row;
                    $load = $row[3] ?? null;
                    if (! $item = $byId->get($seeded->get('exercises:'.Str::slug($exercise)) ?? '') ?? $catalog->get($exercise)) {
                        continue;
                    }
                    $exercises[] = [
                        'exercise_id' => $item->id, 'sets' => $sets, 'muscle' => $item->muscle_group, 'phase' => 'main', 'rest_seconds' => 60,
                        'load_unit' => 'kg', 'load' => $item->tracking_type === 'strength' ? $load : null,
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

    /** Older copies had reps but no starting weight. Fill those gaps and leave the trainer's own loads alone. */
    private static function fillMissingLoads(Program $program, array $sessions): Program
    {
        $loads = [];
        foreach ($sessions as [, $list]) {
            foreach ($list as $row) {
                if (array_key_exists(3, $row) && $row[3] !== null) {
                    $loads[$row[0]] = $row[3];
                }
            }
        }
        $changed = false;
        $days = $program->days;
        foreach ($days as $d => $day) {
            foreach ($day['exercises'] as $i => $exercise) {
                if (($exercise['tracking_type'] ?? '') === 'strength' && ($exercise['load'] ?? null) === null && isset($loads[$exercise['name']])) {
                    $days[$d]['exercises'][$i]['load'] = $loads[$exercise['name']];
                    $changed = true;
                }
            }
        }
        if ($changed) {
            $program->update(['days' => $days]);
        }

        return $program->refresh();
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
