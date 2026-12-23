<?php

namespace App\Http\Controllers;

class CatalogRules
{
    public static function exercise(): array
    {
        return [
            'name' => 'required|string|max:120', 'category' => 'required|in:strength,cardio,mobility,other',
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
            'source' => 'nullable|string|max:190',
        ];
    }
}
