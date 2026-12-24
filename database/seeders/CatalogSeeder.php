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
        ['Front squat', 'strength', 'Legs', 'Barbell', 'strength'], ['Sumo deadlift', 'strength', 'Legs', 'Barbell', 'strength'],
        ['Trap bar deadlift', 'strength', 'Legs', 'Trap bar', 'strength'], ['Bulgarian split squat', 'strength', 'Legs', 'Dumbbell', 'strength'],
        ['Reverse lunge', 'strength', 'Legs', 'Dumbbell', 'strength'], ['Step-up', 'strength', 'Legs', 'Box', 'strength'],
        ['Hack squat', 'strength', 'Quadriceps', 'Hack squat machine', 'strength'], ['Pendulum squat', 'strength', 'Quadriceps', 'Pendulum squat machine', 'strength'],
        ['Belt squat', 'strength', 'Legs', 'Belt squat machine', 'strength'], ['Smith squat', 'strength', 'Legs', 'Smith machine', 'strength'],
        ['Standing calf raise', 'strength', 'Calves', 'Standing calf raise machine', 'strength'], ['Seated calf raise', 'strength', 'Calves', 'Seated calf raise machine', 'strength'],
        ['Seated leg curl', 'strength', 'Hamstrings', 'Seated leg curl machine', 'strength'], ['Lying leg curl', 'strength', 'Hamstrings', 'Leg curl machine', 'strength'],
        ['Glute bridge', 'strength', 'Glutes', 'Mat', 'strength'], ['Machine hip thrust', 'strength', 'Glutes', 'Hip thrust machine', 'strength'],
        ['Cable glute kickback', 'strength', 'Glutes', 'Cable machine', 'strength'], ['Hip abduction', 'strength', 'Glutes', 'Hip abduction machine', 'strength'],
        ['Hip adduction', 'strength', 'Adductors', 'Hip adduction machine', 'strength'], ['Nordic hamstring curl', 'strength', 'Hamstrings', 'Mat', 'strength'],
        ['Incline barbell bench press', 'strength', 'Chest', 'Barbell', 'strength'], ['Flat dumbbell press', 'strength', 'Chest', 'Dumbbell', 'strength'],
        ['Machine chest press', 'strength', 'Chest', 'Chest press machine', 'strength'], ['Pec deck fly', 'strength', 'Chest', 'Pec deck', 'strength'],
        ['Decline push-up', 'strength', 'Chest', 'Bodyweight', 'strength'], ['Chest dip', 'strength', 'Chest', 'Dip station', 'strength'],
        ['Barbell bent-over row', 'strength', 'Back', 'Barbell', 'strength'], ['Chest-supported dumbbell row', 'strength', 'Back', 'Dumbbell', 'strength'],
        ['T-bar row', 'strength', 'Back', 'T-bar row machine', 'strength'], ['Machine high row', 'strength', 'Back', 'High row machine', 'strength'],
        ['Single-arm cable row', 'strength', 'Back', 'Cable machine', 'strength'], ['Straight-arm pulldown', 'strength', 'Back', 'Cable machine', 'strength'],
        ['Chin-up', 'strength', 'Back', 'Pull-up bar', 'strength'], ['Assisted pull-up', 'strength', 'Back', 'Assisted pull-up machine', 'strength'],
        ['Back extension', 'strength', 'Lower back', 'Roman chair', 'strength'], ['Barbell overhead press', 'strength', 'Shoulders', 'Barbell', 'strength'],
        ['Machine shoulder press', 'strength', 'Shoulders', 'Shoulder press machine', 'strength'], ['Arnold press', 'strength', 'Shoulders', 'Dumbbell', 'strength'],
        ['Cable lateral raise', 'strength', 'Shoulders', 'Cable machine', 'strength'], ['Rear delt fly', 'strength', 'Shoulders', 'Dumbbell', 'strength'],
        ['Reverse pec deck fly', 'strength', 'Shoulders', 'Pec deck', 'strength'], ['Face pull', 'strength', 'Shoulders', 'Cable machine', 'strength'],
        ['Dumbbell shrug', 'strength', 'Traps', 'Dumbbell', 'strength'], ['Barbell curl', 'strength', 'Biceps', 'Barbell', 'strength'],
        ['Hammer curl', 'strength', 'Biceps', 'Dumbbell', 'strength'], ['Preacher curl', 'strength', 'Biceps', 'Preacher curl bench', 'strength'],
        ['Cable curl', 'strength', 'Biceps', 'Cable machine', 'strength'], ['Incline dumbbell curl', 'strength', 'Biceps', 'Dumbbell', 'strength'],
        ['Overhead triceps extension', 'strength', 'Triceps', 'Dumbbell', 'strength'], ['Cable overhead triceps extension', 'strength', 'Triceps', 'Cable machine', 'strength'],
        ['Close-grip bench press', 'strength', 'Triceps', 'Barbell', 'strength'], ['Assisted dip', 'strength', 'Triceps', 'Assisted pull-up machine', 'strength'],
        ['Wrist curl', 'strength', 'Forearms', 'Dumbbell', 'strength'], ['Farmers carry', 'strength', 'Full body', 'Dumbbell', 'distance'],
        ['Side plank', 'strength', 'Core', 'Mat', 'time'], ['Dead bug', 'strength', 'Core', 'Mat', 'strength'],
        ['Bird dog', 'strength', 'Core', 'Mat', 'strength'], ['Hanging knee raise', 'strength', 'Core', 'Pull-up bar', 'strength'],
        ['Cable crunch', 'strength', 'Core', 'Cable machine', 'strength'], ['Machine abdominal crunch', 'strength', 'Core', 'Abdominal crunch machine', 'strength'],
        ['Pallof press', 'strength', 'Core', 'Cable machine', 'strength'], ['Ab wheel rollout', 'strength', 'Core', 'Ab wheel', 'strength'],
        ['Kettlebell swing', 'strength', 'Full body', 'Kettlebell', 'strength'], ['Kettlebell goblet squat', 'strength', 'Legs', 'Kettlebell', 'strength'],
        ['Battle rope waves', 'cardio', 'Full body', 'Battle ropes', 'time'], ['Jump rope', 'cardio', 'Full body', 'Jump rope', 'time'],
        ['Treadmill run', 'cardio', 'Full body', 'Treadmill', 'distance'], ['Incline treadmill walk', 'cardio', 'Full body', 'Treadmill', 'time'],
        ['Elliptical training', 'cardio', 'Full body', 'Elliptical trainer', 'time'], ['Stair climbing', 'cardio', 'Legs', 'Stair climber', 'time'],
        ['Air bike', 'cardio', 'Full body', 'Air bike', 'time'], ['Recumbent cycling', 'cardio', 'Legs', 'Recumbent bike', 'time'],
        ['Ski ergometer', 'cardio', 'Full body', 'Ski ergometer', 'distance'], ['Sled push', 'cardio', 'Full body', 'Training sled', 'distance'],
        ['Box step cardio', 'cardio', 'Legs', 'Box', 'time'], ['Outdoor walking', 'cardio', 'Full body', 'None', 'distance'],
        ['Outdoor running', 'cardio', 'Full body', 'None', 'distance'], ['Mountain climber', 'cardio', 'Full body', 'Mat', 'time'],
        ['Cat cow', 'mobility', 'Back', 'Mat', 'strength'], ['Thoracic rotation', 'mobility', 'Back', 'Mat', 'strength'],
        ['Hamstring stretch', 'mobility', 'Hamstrings', 'Mat', 'time'], ['Calf stretch', 'mobility', 'Calves', 'Bodyweight', 'time'],
        ['Ankle mobility drill', 'mobility', 'Ankles', 'Bodyweight', 'strength'], ['Shoulder wall slide', 'mobility', 'Shoulders', 'Bodyweight', 'strength'],
        ['Child pose', 'mobility', 'Back', 'Mat', 'time'], ['90/90 hip rotation', 'mobility', 'Hips', 'Mat', 'strength'],
        ['Dumbbell Romanian deadlift', 'strength', 'Hamstrings', 'Dumbbell', 'strength'], ['Dumbbell front squat', 'strength', 'Legs', 'Dumbbell', 'strength'],
        ['Dumbbell step-up', 'strength', 'Legs', 'Dumbbell', 'strength'], ['Dumbbell floor press', 'strength', 'Chest', 'Dumbbell', 'strength'],
        ['Dumbbell pullover', 'strength', 'Back', 'Dumbbell', 'strength'], ['Dumbbell reverse fly', 'strength', 'Shoulders', 'Dumbbell', 'strength'],
        ['Dumbbell concentration curl', 'strength', 'Biceps', 'Dumbbell', 'strength'], ['Dumbbell triceps kickback', 'strength', 'Triceps', 'Dumbbell', 'strength'],
        ['Dumbbell suitcase carry', 'strength', 'Core', 'Dumbbell', 'distance'], ['Barbell good morning', 'strength', 'Hamstrings', 'Barbell', 'strength'],
        ['Barbell hip thrust', 'strength', 'Glutes', 'Barbell', 'strength'], ['Barbell reverse lunge', 'strength', 'Legs', 'Barbell', 'strength'],
        ['Kettlebell deadlift', 'strength', 'Legs', 'Kettlebell', 'strength'], ['Kettlebell single-arm row', 'strength', 'Back', 'Kettlebell', 'strength'],
        ['Kettlebell overhead press', 'strength', 'Shoulders', 'Kettlebell', 'strength'], ['Kettlebell suitcase carry', 'strength', 'Core', 'Kettlebell', 'distance'],
        ['Kettlebell Turkish get-up', 'strength', 'Full body', 'Kettlebell', 'strength'], ['EZ bar curl', 'strength', 'Biceps', 'EZ bar', 'strength'],
        ['EZ bar lying triceps extension', 'strength', 'Triceps', 'EZ bar', 'strength'], ['Resistance band row', 'strength', 'Back', 'Resistance band', 'strength'],
        ['Resistance band chest press', 'strength', 'Chest', 'Resistance band', 'strength'], ['Resistance band lateral walk', 'strength', 'Glutes', 'Resistance band', 'strength'],
        ['Resistance band pull-apart', 'strength', 'Shoulders', 'Resistance band', 'strength'], ['Resistance band biceps curl', 'strength', 'Biceps', 'Resistance band', 'strength'],
        ['Medicine ball chest pass', 'strength', 'Chest', 'Medicine ball', 'strength'], ['Medicine ball rotational throw', 'strength', 'Core', 'Medicine ball', 'strength'],
        ['Weight plate front raise', 'strength', 'Shoulders', 'Weight plate', 'strength'], ['Suspension trainer row', 'strength', 'Back', 'Suspension trainer', 'strength'],
        ['Suspension trainer squat', 'strength', 'Legs', 'Suspension trainer', 'strength'], ['Foam rolling calves', 'mobility', 'Calves', 'Foam roller', 'time'],
        ['Foam rolling upper back', 'mobility', 'Back', 'Foam roller', 'time'],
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
        ['Hack squat machine', 'hack-squat-machine', 'Legs', ['Hack squat']], ['Pendulum squat machine', 'pendulum-squat-machine', 'Legs', ['Pendulum squat']],
        ['Belt squat machine', 'belt-squat-machine', 'Legs', ['Belt squat']], ['Seated leg curl machine', 'seated-leg-curl-machine', 'Legs', ['Seated leg curl']],
        ['Standing calf raise machine', 'standing-calf-raise-machine', 'Legs', ['Standing calf raise']], ['Seated calf raise machine', 'seated-calf-raise-machine', 'Legs', ['Seated calf raise']],
        ['Hip thrust machine', 'hip-thrust-machine', 'Legs', ['Machine hip thrust']], ['Hip abduction machine', 'hip-abduction-machine', 'Legs', ['Hip abduction']],
        ['Hip adduction machine', 'hip-adduction-machine', 'Legs', ['Hip adduction']], ['T-bar row machine', 't-bar-row-machine', 'Upper body', ['T-bar row']],
        ['High row machine', 'high-row-machine', 'Upper body', ['Machine high row']], ['Roman chair', 'roman-chair', 'Core', ['Back extension']],
        ['Abdominal crunch machine', 'abdominal-crunch-machine', 'Core', ['Machine abdominal crunch']], ['Preacher curl bench', 'preacher-curl-bench', 'Free weights', ['Preacher curl']],
        ['Dip station', 'dip-station', 'Upper body', ['Chest dip']], ['Adjustable bench', 'adjustable-bench', 'Free weights', ['Incline dumbbell press', 'Flat dumbbell press', 'Chest-supported dumbbell row', 'Incline dumbbell curl']],
        ['Functional trainer', 'functional-trainer', 'Cable', ['Cable lateral raise', 'Cable glute kickback', 'Face pull', 'Pallof press', 'Cable curl']],
        ['Air bike', 'air-bike', 'Cardio', ['Air bike']], ['Recumbent bike', 'recumbent-bike', 'Cardio', ['Recumbent cycling']],
        ['Ski ergometer', 'ski-ergometer', 'Cardio', ['Ski ergometer']], ['Training sled', 'training-sled', 'Functional', ['Sled push']],
        ['Battle ropes', 'battle-ropes', 'Functional', ['Battle rope waves']], ['Plyometric box', 'plyometric-box', 'Functional', ['Step-up', 'Box step cardio']],
        ['Kettlebells', 'kettlebells', 'Free weights', ['Kettlebell swing', 'Kettlebell goblet squat', 'Kettlebell deadlift', 'Kettlebell single-arm row', 'Kettlebell overhead press', 'Kettlebell suitcase carry', 'Kettlebell Turkish get-up']], ['Trap bar', 'trap-bar', 'Free weights', ['Trap bar deadlift']],
        ['Ab wheel', 'ab-wheel', 'Core', ['Ab wheel rollout']],
        ['Dumbbells', 'dumbbells', 'Free weights', ['Goblet squat', 'Dumbbell lunge', 'Incline dumbbell press', 'Overhead press', 'Lateral raise', 'Dumbbell row', 'Biceps curl', 'Bulgarian split squat', 'Reverse lunge', 'Flat dumbbell press', 'Chest-supported dumbbell row', 'Arnold press', 'Rear delt fly', 'Dumbbell shrug', 'Hammer curl', 'Incline dumbbell curl', 'Overhead triceps extension', 'Wrist curl', 'Farmers carry', 'Dumbbell Romanian deadlift', 'Dumbbell front squat', 'Dumbbell step-up', 'Dumbbell floor press', 'Dumbbell pullover', 'Dumbbell reverse fly', 'Dumbbell concentration curl', 'Dumbbell triceps kickback', 'Dumbbell suitcase carry']],
        ['Barbells', 'barbells', 'Free weights', ['Back squat', 'Romanian deadlift', 'Deadlift', 'Hip thrust', 'Bench press', 'Front squat', 'Sumo deadlift', 'Incline barbell bench press', 'Barbell bent-over row', 'Barbell overhead press', 'Barbell curl', 'Close-grip bench press', 'Barbell good morning', 'Barbell hip thrust', 'Barbell reverse lunge']],
        ['EZ bar', 'ez-bar', 'Free weights', ['EZ bar curl', 'EZ bar lying triceps extension']], ['Weight plates', 'weight-plates', 'Free weights', ['Weight plate front raise']],
        ['Flat bench', 'flat-bench', 'Free weights', ['Bench press', 'Flat dumbbell press', 'Dumbbell row', 'Hip thrust']],
        ['Resistance bands', 'resistance-bands', 'Accessories', ['Resistance band row', 'Resistance band chest press', 'Resistance band lateral walk', 'Resistance band pull-apart', 'Resistance band biceps curl']],
        ['Medicine ball', 'medicine-ball', 'Functional', ['Medicine ball chest pass', 'Medicine ball rotational throw']],
        ['Suspension trainer', 'suspension-trainer', 'Functional', ['Suspension trainer row', 'Suspension trainer squat']],
        ['Pull-up bar', 'pull-up-bar', 'Accessories', ['Pull-up', 'Chin-up', 'Hanging knee raise']],
        ['Exercise mat', 'exercise-mat', 'Accessories', ['Plank', 'Crunch', 'Glute bridge', 'Side plank', 'Dead bug', 'Bird dog', 'Nordic hamstring curl', 'Hip flexor stretch', 'Cat cow', 'Thoracic rotation', 'Hamstring stretch', 'Child pose', 'Mountain climber']],
        ['Jump rope', 'jump-rope', 'Cardio', ['Jump rope']], ['Foam roller', 'foam-roller', 'Accessories', ['Foam rolling calves', 'Foam rolling upper back']],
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
        // Common international staples. All values are approximate for the stated portion, not laboratory data.
        ['Quinoa, cooked', 'quinoa-cooked', 'Grains', '100 g', 120, 4.4, 21.3, 1.9], ['Couscous, cooked', 'couscous-cooked', 'Grains', '100 g', 112, 3.8, 23.2, 0.2],
        ['Bulgur, cooked', 'bulgur-cooked', 'Grains', '100 g', 83, 3.1, 18.6, 0.2], ['Pasta, cooked', 'pasta-cooked', 'Grains', '100 g', 158, 5.8, 30.9, 0.9],
        ['Soba noodles, cooked', 'soba-cooked', 'Grains', '100 g', 99, 5.1, 21.4, 0.1], ['Rice noodles, cooked', 'rice-noodles', 'Grains', '100 g', 109, 0.9, 24.9, 0.2],
        ['Corn tortilla', 'corn-tortilla', 'Grains', '1 piece (28 g)', 62, 1.6, 12.5, 0.8], ['Whole wheat pita', 'whole-wheat-pita', 'Grains', '1 piece (60 g)', 160, 6, 33, 1.5],
        ['Sourdough bread', 'sourdough-bread', 'Grains', '1 slice (40 g)', 110, 4, 21, 1], ['Plain bagel', 'plain-bagel', 'Grains', '1 bagel (95 g)', 250, 10, 49, 1.5],
        ['Buckwheat, cooked', 'buckwheat-cooked', 'Grains', '100 g', 92, 3.4, 20, 0.6], ['Millet, cooked', 'millet-cooked', 'Grains', '100 g', 119, 3.5, 23.7, 1],
        ['Barley, cooked', 'barley-cooked', 'Grains', '100 g', 123, 2.3, 28, 0.4], ['Wild rice, cooked', 'wild-rice', 'Grains', '100 g', 101, 4, 21.3, 0.3],
        ['Plain dosa', 'plain-dosa', 'Grains', '1 medium (90 g)', 165, 4, 29, 4], ['Idli', 'idli', 'Grains', '2 pieces (100 g)', 150, 4, 30, 1.5],
        ['Egg whites, cooked', 'egg-whites', 'Protein', '100 g', 52, 11, 0.7, 0.2], ['Turkey breast, roasted', 'turkey-breast', 'Protein', '100 g', 135, 29, 0, 1.6],
        ['Chicken thigh, roasted skinless', 'chicken-thigh', 'Protein', '100 g', 180, 25, 0, 8], ['Lean beef, cooked', 'lean-beef', 'Protein', '100 g', 200, 29, 0, 8.5],
        ['Pork tenderloin, roasted', 'pork-tenderloin', 'Protein', '100 g', 143, 26, 0, 3.5], ['Salmon, cooked', 'salmon', 'Protein', '100 g', 206, 22, 0, 12],
        ['Tuna, canned in water', 'tuna-water', 'Protein', '100 g drained', 116, 25.5, 0, 1], ['Cod, cooked', 'cod-cooked', 'Protein', '100 g', 105, 23, 0, 0.9],
        ['Sardines, canned', 'sardines', 'Protein', '100 g drained', 208, 24.6, 0, 11.5], ['Shrimp, cooked', 'shrimp-cooked', 'Protein', '100 g', 99, 24, 0.2, 0.3],
        ['Tempeh', 'tempeh', 'Protein', '100 g', 192, 20, 8, 11], ['Edamame, shelled', 'edamame', 'Protein', '100 g', 121, 11.9, 8.9, 5.2],
        ['Chickpeas, cooked', 'chickpeas-cooked', 'Protein', '100 g', 164, 8.9, 27.4, 2.6], ['Black beans, cooked', 'black-beans', 'Protein', '100 g', 132, 8.9, 23.7, 0.5],
        ['Kidney beans, cooked', 'kidney-beans', 'Protein', '100 g', 127, 8.7, 22.8, 0.5], ['Lentils, cooked plain', 'lentils-plain', 'Protein', '100 g', 116, 9, 20, 0.4],
        ['White beans, cooked', 'white-beans', 'Protein', '100 g', 139, 9.7, 25, 0.4], ['Hummus', 'hummus', 'Protein', '2 tbsp (30 g)', 75, 2.4, 4.5, 5],
        ['Greek yogurt, plain nonfat', 'greek-yogurt', 'Dairy', '100 g', 59, 10, 3.6, 0.4], ['Cottage cheese, low fat', 'cottage-cheese', 'Dairy', '100 g', 82, 11, 4.3, 2.3],
        ['Skim milk', 'skim-milk', 'Dairy', '250 ml', 85, 8.5, 12.5, 0.2], ['Cheddar cheese', 'cheddar', 'Dairy', '30 g', 121, 7.5, 0.4, 10],
        ['Mozzarella cheese', 'mozzarella', 'Dairy', '30 g', 85, 7, 1, 6], ['Feta cheese', 'feta', 'Dairy', '30 g', 80, 4.3, 1.2, 6.4],
        ['Kefir, plain', 'kefir', 'Dairy', '250 ml', 125, 9, 12, 4], ['Unsweetened soy milk', 'soy-milk', 'Beverages', '250 ml', 83, 8, 4, 4],
        ['Unsweetened almond milk', 'almond-milk', 'Beverages', '250 ml', 38, 1.5, 1.5, 3.1], ['Oat milk', 'oat-milk', 'Beverages', '250 ml', 120, 3, 16, 5],
        ['Black coffee, unsweetened', 'black-coffee', 'Beverages', '240 ml', 2, 0.3, 0, 0], ['Green tea, unsweetened', 'green-tea', 'Beverages', '240 ml', 2, 0, 0, 0],
        ['Coconut water', 'coconut-water', 'Beverages', '250 ml', 45, 0.5, 11, 0], ['Orange juice', 'orange-juice', 'Beverages', '250 ml', 112, 1.7, 26, 0.5],
        ['Blueberries', 'blueberries', 'Fruit', '100 g', 57, 0.7, 14.5, 0.3], ['Strawberries', 'strawberries', 'Fruit', '100 g', 32, 0.7, 7.7, 0.3],
        ['Raspberries', 'raspberries', 'Fruit', '100 g', 52, 1.2, 11.9, 0.7], ['Grapes', 'grapes', 'Fruit', '100 g', 69, 0.7, 18.1, 0.2],
        ['Pear', 'pear', 'Fruit', '1 medium (178 g)', 101, 0.6, 27, 0.3], ['Kiwi', 'kiwi', 'Fruit', '100 g', 61, 1.1, 14.7, 0.5],
        ['Pineapple', 'pineapple', 'Fruit', '100 g', 50, 0.5, 13.1, 0.1], ['Watermelon', 'watermelon', 'Fruit', '100 g', 30, 0.6, 7.6, 0.2],
        ['Pomegranate', 'pomegranate', 'Fruit', '100 g', 83, 1.7, 18.7, 1.2], ['Guava', 'guava', 'Fruit', '100 g', 68, 2.6, 14.3, 1],
        ['Avocado', 'avocado', 'Fruit', '100 g', 160, 2, 8.5, 14.7], ['Dates, dried', 'dates', 'Fruit', '30 g', 83, 0.5, 22.5, 0.1],
        ['Broccoli, steamed', 'broccoli', 'Vegetables', '100 g', 35, 2.4, 7.2, 0.4], ['Cauliflower, cooked', 'cauliflower', 'Vegetables', '100 g', 23, 1.8, 4.1, 0.5],
        ['Spinach, raw', 'spinach', 'Vegetables', '100 g', 23, 2.9, 3.6, 0.4], ['Kale, raw', 'kale', 'Vegetables', '100 g', 35, 2.9, 4.4, 1.5],
        ['Carrots, raw', 'carrots', 'Vegetables', '100 g', 41, 0.9, 9.6, 0.2], ['Cucumber', 'cucumber', 'Vegetables', '100 g', 15, 0.7, 3.6, 0.1],
        ['Tomato', 'tomato', 'Vegetables', '100 g', 18, 0.9, 3.9, 0.2], ['Bell pepper', 'bell-pepper', 'Vegetables', '100 g', 31, 1, 6, 0.3],
        ['Green peas, cooked', 'green-peas', 'Vegetables', '100 g', 84, 5.4, 15.6, 0.2], ['Sweetcorn, cooked', 'sweetcorn', 'Vegetables', '100 g', 96, 3.4, 21, 1.5],
        ['Mushrooms, cooked', 'mushrooms', 'Vegetables', '100 g', 28, 3.6, 5.3, 0.5], ['Zucchini', 'zucchini', 'Vegetables', '100 g', 17, 1.2, 3.1, 0.3],
        ['Beetroot, boiled', 'beetroot', 'Vegetables', '100 g', 44, 1.7, 10, 0.2], ['Asparagus, cooked', 'asparagus', 'Vegetables', '100 g', 22, 2.4, 4.1, 0.2],
        ['Walnuts', 'walnuts', 'Nuts & seeds', '30 g', 196, 4.6, 4.1, 19.6], ['Cashews', 'cashews', 'Nuts & seeds', '30 g', 166, 5.5, 9, 13.2],
        ['Pistachios', 'pistachios', 'Nuts & seeds', '30 g', 168, 6.1, 8.2, 13.6], ['Pumpkin seeds', 'pumpkin-seeds', 'Nuts & seeds', '30 g', 168, 9, 3.2, 14.7],
        ['Chia seeds', 'chia-seeds', 'Nuts & seeds', '15 g', 73, 2.5, 6.3, 4.6], ['Flaxseed', 'flaxseed', 'Nuts & seeds', '15 g', 80, 2.7, 4.3, 6.3],
        ['Olive oil', 'olive-oil', 'Oils & fats', '1 tbsp (14 g)', 119, 0, 0, 13.5], ['Ghee', 'ghee', 'Oils & fats', '1 tsp (5 g)', 45, 0, 0, 5],
        ['Butter', 'butter', 'Oils & fats', '1 tbsp (14 g)', 100, 0.1, 0.1, 11.4], ['Tahini', 'tahini', 'Oils & fats', '1 tbsp (15 g)', 89, 2.6, 3.2, 8],
        ['Sushi salmon roll', 'salmon-sushi', 'International meals', '6 pieces (180 g)', 300, 14, 45, 8], ['Miso soup', 'miso-soup', 'International meals', '1 bowl (240 g)', 65, 4, 8, 2],
        ['Vegetable fried rice', 'veg-fried-rice', 'International meals', '1 cup (200 g)', 250, 6, 38, 8], ['Chicken biryani', 'chicken-biryani', 'International meals', '1 bowl (250 g)', 400, 22, 48, 13],
        ['Chicken burrito bowl', 'chicken-burrito-bowl', 'International meals', '1 bowl (350 g)', 500, 30, 58, 17], ['Bean taco', 'bean-taco', 'International meals', '1 taco (110 g)', 200, 8, 28, 7],
        ['Falafel, baked', 'falafel', 'International meals', '100 g', 250, 11, 31, 9], ['Tabbouleh', 'tabbouleh', 'International meals', '100 g', 120, 3, 14, 6],
        ['Chicken souvlaki', 'chicken-souvlaki', 'International meals', '100 g', 180, 27, 2, 7], ['Spaghetti with tomato sauce', 'spaghetti-tomato', 'International meals', '250 g', 330, 10, 62, 5],
        ['Pad Thai with chicken', 'pad-thai', 'International meals', '250 g', 420, 22, 55, 13], ['Pho with beef', 'beef-pho', 'International meals', '1 bowl (450 g)', 400, 28, 50, 10],
        ['Bibimbap', 'bibimbap', 'International meals', '1 bowl (350 g)', 475, 22, 65, 14], ['Kimchi', 'kimchi', 'Vegetables', '100 g', 15, 1.1, 2.4, 0.5],
        ['Nepali dal bhat tarkari', 'dal-bhat-tarkari', 'International meals', '1 plate (450 g)', 540, 17, 83, 15], ['Vegetable thukpa', 'vegetable-thukpa', 'International meals', '1 bowl (350 g)', 275, 8, 48, 6],
        ['Vegetable khichdi', 'vegetable-khichdi', 'International meals', '1 bowl (250 g)', 285, 10, 47, 7], ['Palak paneer', 'palak-paneer', 'International meals', '1 bowl (200 g)', 310, 14, 12, 23],
        ['Popcorn, air popped', 'popcorn-air', 'Snacks', '3 cups (24 g)', 93, 3.1, 18.7, 1.1], ['Dark chocolate', 'dark-chocolate', 'Snacks', '20 g', 120, 1.6, 9, 8.5],
        ['Granola', 'granola', 'Snacks', '40 g', 180, 4, 26, 7], ['Rice cakes, plain', 'rice-cakes', 'Snacks', '2 cakes (18 g)', 70, 1.4, 14.5, 0.6],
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
            if (! $item->image_path) {
                $type = explode('/', $path, 2)[0];
                $image = is_file(database_path("seeders/catalog-images/$path")) ? $path : "placeholders/$type.jpg";
                if (is_file(database_path("seeders/catalog-images/$image"))) {
                    $item->forceFill(['image_path' => "seed:$image"])->save();
                }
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
                $machine = Machine::firstOrCreate(['name' => $name, 'trainer_id' => null], ['category' => $category, 'status' => 'published']);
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
