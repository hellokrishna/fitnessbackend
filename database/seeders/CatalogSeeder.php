<?php

namespace Database\Seeders;

use App\Models\CatalogCategory;
use App\Models\Exercise;
use App\Models\Food;
use App\Models\Machine;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Starter exercises, machines and foods with pictures, shared by the Super Admin and every trainer.
 * Each entry is added once: what an administrator later renames, edits or deletes stays that way.
 * Food values are approximate and meant to be checked.
 */
class CatalogSeeder extends Seeder
{
    private const SOURCE = 'Approximate typical values. Verify before relying on them.';

    // name, category, muscle group, equipment, tracked by
    private const EXERCISES = [
        ['Back squat', 'strength', 'Legs', 'Barbell', 'strength'], ['Goblet squat', 'strength', 'Legs', 'Dumbbell', 'strength'],
        ['Romanian deadlift', 'strength', 'Hamstrings', 'Barbell', 'strength'], ['Deadlift', 'strength', 'Back', 'Barbell', 'strength'],
        ['Leg press', 'strength', 'Legs', 'Leg press machine', 'strength'], ['Leg extension', 'strength', 'Quadriceps', 'Leg extension machine', 'strength'],
        ['Leg curl', 'strength', 'Hamstrings', 'Leg curl machine', 'strength'], ['Dumbbell lunge', 'strength', 'Legs', 'Dumbbell', 'strength'],
        ['Hip thrust', 'strength', 'Glutes', 'Barbell', 'strength'], ['Bench press', 'strength', 'Chest', 'Barbell', 'strength'],
        ['Incline dumbbell press', 'strength', 'Chest', 'Dumbbell', 'strength'], ['Cable chest fly', 'strength', 'Chest', 'Cable machine', 'strength'],
        ['Push-up', 'strength', 'Chest', 'Bodyweight', 'strength'], ['Overhead press', 'strength', 'Shoulders', 'Dumbbell', 'strength'],
        ['Lateral raise', 'strength', 'Shoulders', 'Dumbbell', 'strength'], ['Lat pulldown', 'strength', 'Back', 'Cable machine', 'strength'],
        ['Seated cable row', 'strength', 'Back', 'Cable machine', 'strength'], ['Dumbbell row', 'strength', 'Back', 'Dumbbell', 'strength'],
        ['Pull-up', 'strength', 'Back', 'Pull-up bar', 'strength'], ['Biceps curl', 'strength', 'Biceps', 'Dumbbell', 'strength'],
        ['Triceps pushdown', 'strength', 'Triceps', 'Cable machine', 'strength'], ['Plank', 'strength', 'Core', 'Bodyweight', 'time'],
        ['Crunch', 'strength', 'Core', 'Mat', 'strength'], ['Treadmill walk', 'cardio', 'Full body', 'Treadmill', 'time'],
        ['Stationary cycling', 'cardio', 'Legs', 'Stationary bike', 'time'], ['Rowing', 'cardio', 'Full body', 'Rowing machine', 'distance'],
        ['Hip flexor stretch', 'mobility', 'Hips', 'Mat', 'time'],
    ];

    // name, image, category, exercises it supports
    private const MACHINES = [
        ['Treadmill', 'treadmill', 'Cardio', ['Treadmill walk']], ['Rowing machine', 'rowing-machine', 'Cardio', ['Rowing']],
        ['Stationary bike', 'stationary-bike', 'Cardio', ['Stationary cycling']], ['Elliptical trainer', 'elliptical', 'Cardio', []],
        ['Stair climber', 'stair-climber', 'Cardio', []], ['Leg press machine', 'leg-press-machine', 'Legs', ['Leg press']],
        ['Leg extension machine', 'leg-extension-machine', 'Legs', ['Leg extension']], ['Leg curl machine', 'leg-curl-machine', 'Legs', ['Leg curl']],
        ['Smith machine', 'smith-machine', 'Free weights', ['Back squat', 'Bench press', 'Overhead press']],
        ['Squat rack', 'squat-rack', 'Free weights', ['Back squat', 'Romanian deadlift', 'Pull-up']],
        ['Bench press station', 'bench-press-station', 'Free weights', ['Bench press']],
        ['Lat pulldown machine', 'lat-pulldown-machine', 'Cable', ['Lat pulldown']], ['Seated row machine', 'seated-row-machine', 'Cable', ['Seated cable row']],
        ['Cable crossover', 'cable-crossover', 'Cable', ['Cable chest fly', 'Triceps pushdown']],
        ['Chest press machine', 'chest-press-machine', 'Upper body', []], ['Shoulder press machine', 'shoulder-press-machine', 'Upper body', []],
        ['Pec deck', 'pec-deck', 'Upper body', []], ['Assisted pull-up machine', 'assisted-pull-up-machine', 'Upper body', ['Pull-up']],
    ];

    // name, image, category, serving, kcal, protein, carbs, fat
    private const FOODS = [
        ['Cooked white rice', 'cooked-rice', 'Grains', '1 cup (160 g)', 205, 4.3, 45, 0.4], ['Cooked brown rice', 'brown-rice', 'Grains', '1 cup (195 g)', 215, 5, 45, 1.8],
        ['Roti (chapati)', 'roti', 'Grains', '1 piece (40 g)', 110, 3.5, 20, 2], ['Oats porridge', 'oats', 'Grains', '1 bowl (240 g)', 165, 6, 28, 3.5],
        ['Whole wheat bread', 'whole-wheat-bread', 'Grains', '2 slices', 160, 8, 28, 2], ['Beaten rice (chiura)', 'beaten-rice', 'Grains', '1 cup (60 g)', 210, 4, 46, 0.8],
        ['Dhido', 'dhido', 'Grains', '1 bowl (250 g)', 250, 6, 53, 2],
        ['Dal (cooked lentils)', 'dal', 'Protein', '1 bowl (200 g)', 180, 11, 28, 3], ['Boiled egg', 'boiled-egg', 'Protein', '1 egg', 78, 6.3, 0.6, 5.3],
        ['Grilled chicken breast', 'chicken-breast', 'Protein', '100 g', 165, 31, 0, 3.6], ['Chicken curry', 'chicken-curry', 'Protein', '1 bowl (200 g)', 290, 27, 8, 17],
        ['Fish curry', 'fish-curry', 'Protein', '1 bowl (200 g)', 260, 25, 7, 15], ['Tofu', 'tofu', 'Protein', '100 g', 120, 13, 3, 7],
        ['Roasted soybeans', 'roasted-soybeans', 'Protein', '30 g', 135, 11, 9, 7], ['Rajma (kidney bean curry)', 'rajma', 'Protein', '1 bowl (200 g)', 240, 12, 35, 6],
        ['Chana masala', 'chana-masala', 'Protein', '1 bowl (200 g)', 280, 13, 38, 9], ['Whey protein shake', 'whey-shake', 'Protein', '1 scoop in water', 120, 24, 3, 1.5],
        ['Milk', 'milk', 'Dairy', '1 glass (250 ml)', 150, 8, 12, 8], ['Curd (plain yogurt)', 'curd', 'Dairy', '1 bowl (200 g)', 125, 7, 9, 6.5],
        ['Paneer', 'paneer', 'Dairy', '100 g', 295, 18, 4, 23],
        ['Banana', 'banana', 'Fruit', '1 medium', 105, 1.3, 27, 0.4], ['Apple', 'apple', 'Fruit', '1 medium', 95, 0.5, 25, 0.3],
        ['Orange', 'orange', 'Fruit', '1 medium', 62, 1.2, 15, 0.2], ['Mango', 'mango', 'Fruit', '1 cup (165 g)', 100, 1.4, 25, 0.6],
        ['Papaya', 'papaya', 'Fruit', '1 cup (145 g)', 62, 0.7, 16, 0.4],
        ['Mixed vegetable curry', 'vegetable-curry', 'Vegetables', '1 bowl (200 g)', 160, 4, 20, 8], ['Spinach saag', 'spinach-saag', 'Vegetables', '1 bowl (200 g)', 120, 6, 9, 7],
        ['Green salad', 'green-salad', 'Vegetables', '1 bowl (150 g)', 30, 1.5, 6, 0.3], ['Boiled potato', 'boiled-potato', 'Vegetables', '1 medium (150 g)', 130, 2.8, 30, 0.2],
        ['Sweet potato', 'sweet-potato', 'Vegetables', '1 medium (150 g)', 135, 2.4, 31, 0.2],
        ['Roasted chana', 'roasted-chana', 'Snacks', '30 g', 110, 6, 18, 1.6], ['Sprouted mung beans', 'sprouts', 'Snacks', '1 cup (100 g)', 30, 3, 6, 0.2],
        ['Almonds', 'almonds', 'Snacks', '30 g', 175, 6, 6, 15], ['Peanut butter', 'peanut-butter', 'Snacks', '2 tbsp (32 g)', 190, 8, 7, 16],
        ['Chicken momo', 'chicken-momo', 'Snacks', '8 pieces', 350, 20, 38, 13], ['Vegetable momo', 'veg-momo', 'Snacks', '8 pieces', 280, 8, 46, 7],
    ];

    public function run(): void
    {
        $seeded = DB::table('catalog_seeds')->pluck('item_id', 'key')->all();

        /** Adds the entry unless it was added before; a matching item without a picture receives one. */
        $once = function (string $key, callable $make) use (&$seeded) {
            if (array_key_exists($key, $seeded)) {
                return;
            }
            $item = $make();
            DB::table('catalog_seeds')->insert(['key' => $key, 'item_id' => $item->id]);
            $seeded[$key] = $item->id;
        };
        $picture = function ($item, string $path) {
            if (! $item->image_path && is_file(database_path("seeders/catalog-images/$path"))) {
                $item->forceFill(['image_path' => "seed:$path"])->save();
            }

            return $item;
        };

        foreach (['machines' => array_column(self::MACHINES, 2), 'foods' => array_column(self::FOODS, 2)] as $type => $names) {
            foreach (array_unique($names) as $name) {
                $once("category:$type:".Str::slug($name), fn () => CatalogCategory::firstOrCreate(['type' => $type, 'name' => $name]));
            }
        }

        foreach (self::EXERCISES as [$name, $category, $muscle, $equipment, $tracking]) {
            $slug = Str::slug($name);
            $once("exercises:$slug", fn () => $picture(Exercise::firstOrCreate(['name' => $name, 'trainer_id' => null],
                ['category' => $category, 'muscle_group' => $muscle, 'equipment' => $equipment, 'tracking_type' => $tracking]), "exercises/$slug.jpg"));
        }

        foreach (self::MACHINES as [$name, $image, $category, $exercises]) {
            $once("machines:$image", function () use ($name, $image, $category, $exercises, &$seeded, $picture) {
                $machine = Machine::firstOrCreate(['name' => $name], ['category' => $category, 'status' => 'published']);
                if ($machine->wasRecentlyCreated) {
                    $ids = array_map(fn ($e) => $seeded['exercises:'.Str::slug($e)] ?? null, $exercises);
                    $machine->exercises()->sync(Exercise::whereKey(array_filter($ids))->pluck('id'));
                }

                return $picture($machine, "machines/$image.jpg");
            });
        }

        foreach (self::FOODS as [$name, $image, $category, $serving, $kcal, $protein, $carbs, $fat]) {
            $once("foods:$image", fn () => $picture(Food::firstOrCreate(['name' => $name, 'owner_user_id' => null],
                ['category' => $category, 'serving_label' => $serving, 'kcal' => $kcal, 'protein_g' => $protein,
                    'carbs_g' => $carbs, 'fat_g' => $fat, 'source' => self::SOURCE]), "foods/$image.jpg"));
        }
    }
}
