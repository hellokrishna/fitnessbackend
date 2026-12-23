<?php

namespace App\Http\Controllers;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class CatalogRules
{
    public static function exercise(): array
    {
        return [
            'name' => 'required|string|max:120', 'category' => ['required', self::category('exercises')],
            'muscle_group' => 'nullable|string|max:60', 'equipment' => 'nullable|string|max:60',
            'tracking_type' => 'required|in:strength,time,distance', 'instructions' => 'nullable|string|max:3000',
            'media_url' => 'nullable|url:https|max:500',
        ];
    }

    public static function food(): array
    {
        return [
            'name' => 'required|string|max:120', 'serving_label' => 'required|string|max:60',
            'kcal' => 'nullable|numeric|between:0,5000', 'protein_g' => 'nullable|numeric|between:0,500',
            'carbs_g' => 'nullable|numeric|between:0,1000', 'fat_g' => 'nullable|numeric|between:0,500',
            'source' => 'nullable|string|max:190', 'category' => ['nullable', self::category('foods')],
        ];
    }

    /** One of the categories the administrator manages. */
    public static function category(string $type): Exists
    {
        return Rule::exists('catalog_categories', 'name')->where('type', $type);
    }
}
