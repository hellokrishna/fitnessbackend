<?php

namespace Database\Seeders;

use App\Domain\FitnessPlans;
use App\Models\Exercise;
use App\Models\FitnessPlanListing;
use App\Models\Food;
use Illuminate\Database\Seeder;

class FitnessPlanSeeder extends Seeder
{
    public function run(): void
    {
        $exerciseNames = ['Goblet squat', 'Push-up', 'Dumbbell row', 'Plank', 'Dumbbell Romanian deadlift', 'Overhead press'];
        $exercises = Exercise::whereNull('trainer_id')->where('status', 'published')->whereIn('name', $exerciseNames)->pluck('id', 'name');
        if ($exercises->count() === count($exerciseNames) && ! FitnessPlanListing::where('seed_key', 'nexis-starter-workout')->exists()) {
            $sets = fn (string $name, int $reps = 8) => ['exercise_id' => $exercises[$name], 'sets' => 2, 'reps' => $reps, 'rest_seconds' => 90, 'duration_seconds' => 20];
            $content = FitnessPlans::prepare(['workouts' => [
                ['offset' => 0, 'title' => 'Full body A', 'exercises' => [$sets('Goblet squat'), $sets('Push-up'), $sets('Dumbbell row'), $sets('Plank')]],
                ['offset' => 3, 'title' => 'Full body B', 'exercises' => [$sets('Dumbbell Romanian deadlift'), $sets('Overhead press'), $sets('Dumbbell row'), $sets('Plank')]],
            ], 'meals' => []]);
            FitnessPlanListing::create(['seed_key' => 'nexis-starter-workout', 'title' => 'Nexis • 4-week fitness foundation', 'description' => 'Two adaptable full-body sessions each week using dumbbells and bodyweight. For adults familiar with the movements; use comfortable effort, adapt exercises as needed, and take recovery days. No prescribed lifting weight.', 'level' => 'beginner', 'price_minor' => 0, 'status' => 'published', 'content' => $content] + FitnessPlans::summary($content));
        }
        $foodNames = ['Oats porridge', 'Banana', 'Curd (plain yogurt)', 'Roti (chapati)', 'Dal (cooked lentils)', 'Mixed vegetable curry', 'Tofu', 'Spinach saag', 'Apple', 'Milk', 'Chickpeas, cooked'];
        $foods = Food::whereNull('owner_user_id')->where('status', 'published')->whereIn('name', $foodNames)->pluck('id', 'name');
        if ($foods->count() === count($foodNames) && ! FitnessPlanListing::where('seed_key', 'nexis-meal-ideas')->exists()) {
            $ideas = [
                ['breakfast', ['Oats porridge', 'Banana', 'Curd (plain yogurt)']],
                ['lunch', ['Roti (chapati)', 'Dal (cooked lentils)', 'Mixed vegetable curry']],
                ['dinner', ['Roti (chapati)', 'Tofu', 'Spinach saag']],
                ['breakfast', ['Oats porridge', 'Apple', 'Milk']],
                ['lunch', ['Roti (chapati)', 'Chickpeas, cooked', 'Mixed vegetable curry']],
                ['dinner', ['Roti (chapati)', 'Dal (cooked lentils)', 'Spinach saag']],
                ['breakfast', ['Oats porridge', 'Banana', 'Milk']],
            ];
            $meals = [];
            foreach ($ideas as $offset => [$type, $names]) {
                $meals[] = ['offset' => $offset, 'meal_type' => $type, 'items' => array_map(fn ($name) => ['food_id' => $foods[$name], 'servings' => 1], $names)];
            }
            $content = FitnessPlans::prepare(['workouts' => [], 'meals' => $meals]);
            FitnessPlanListing::create(['seed_key' => 'nexis-meal-ideas', 'title' => 'Nexis • Everyday meal ideas', 'description' => 'A rotating collection of familiar food combinations for four weeks. These are optional meal ideas, not a complete diet or calorie target. Adjust portions to your own needs and preferences before logging.', 'level' => 'general', 'price_minor' => 0, 'status' => 'published', 'content' => $content] + FitnessPlans::summary($content));
        }
    }
}
