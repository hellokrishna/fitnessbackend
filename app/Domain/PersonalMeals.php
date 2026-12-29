<?php

namespace App\Domain;

use App\Models\ClientProfile;
use App\Models\Food;
use App\Models\PersonalMealPlan;
use Illuminate\Support\Facades\Validator;

class PersonalMeals
{
    public static function catalog(ClientProfile $client)
    {
        return Food::where('status', 'published')->where(fn ($q) => $q->whereNull('owner_user_id')->orWhere('owner_user_id', $client->user_id));
    }

    public static function prepare(ClientProfile $client, array $input): array
    {
        $meals = Validator::make($input, [
            'meals' => 'required|array|min:1|max:28',
            'meals.*.planned_on' => 'required|date_format:Y-m-d',
            'meals.*.meal_type' => 'required|in:breakfast,lunch,dinner,snack,other',
            'meals.*.title' => 'nullable|string|max:120',
            'meals.*.planned_time' => 'nullable|date_format:H:i',
            'meals.*.items' => 'required|array|min:1|max:30',
            'meals.*.items.*.food_id' => 'required|string|max:64',
            'meals.*.items.*.servings' => 'required|numeric|between:0.1,50',
        ])->validate()['meals'];
        $ids = collect($meals)->pluck('items.*.food_id')->flatten()->unique();
        $foods = self::catalog($client)->whereIn('id', $ids)->get()->keyBy('id');
        abort_unless($foods->count() === $ids->count(), 422, 'A selected food is unavailable.');
        $today = now($client->timezone);

        return array_map(function ($meal) use ($foods, $today) {
            abort_if($meal['planned_on'] < $today->toDateString() || $meal['planned_on'] > $today->copy()->addYear()->toDateString(), 422, 'Choose a date within the next year.');
            $items = array_map(function ($item) use ($foods) {
                $food = $foods->get($item['food_id']);
                $scale = fn ($v) => $v === null ? null : round((float) $v * (float) $item['servings'], 1);

                return ['food_id' => $food->id, 'name' => $food->name, 'serving_label' => $food->serving_label, 'servings' => (float) $item['servings'],
                    'kcal' => $scale($food->kcal), 'protein_g' => $scale($food->protein_g), 'carbs_g' => $scale($food->carbs_g), 'fat_g' => $scale($food->fat_g), 'source' => $food->source];
            }, $meal['items']);

            return ['planned_on' => $meal['planned_on'], 'meal_type' => $meal['meal_type'], 'title' => $meal['title'] ?? null, 'planned_time' => $meal['planned_time'] ?? null, 'items' => $items];
        }, $meals);
    }

    public static function create(ClientProfile $client, array $meals): array
    {
        return array_map(fn ($meal) => PersonalMealPlan::create(['client_id' => $client->id] + $meal), $meals);
    }
}
