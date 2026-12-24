<?php

namespace App\Domain\Ai\Modules;

use App\Domain\Ai\AiFailure;
use App\Domain\Ai\FoodMatch;
use App\Models\AiConsent;
use App\Models\AiRequest;
use App\Models\ClientPackage;
use App\Models\Food;
use App\Models\Meal;
use App\Models\Relationship;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/** Client-owned: the photo and draft are never shown to the trainer; only the confirmed meal follows nutrition sharing. */
class FoodRecognition extends Module
{
    public const ACTOR = 'client';

    public const VERSION = 'v2';

    private ?Collection $previewFoods = null;

    private ?string $previewUser = null;

    public function rules(): array
    {
        return [];
    }

    private function foods(AiRequest $request)
    {
        return Food::where(fn ($w) => $w->whereNull('owner_user_id')->orWhere('owner_user_id', $request->user_id))->where('status', 'published');
    }

    public function context(AiRequest $request): array
    {
        if (! AiConsent::has($request->client_id, 'food_photo')) {
            throw new AiFailure('consent_missing', 'denied', 'Allow food photo analysis before using this.');
        }
        if (! Relationship::where('client_id', $request->client_id)->where('trainer_id', $request->trainer_id)->where('status', 'active')->exists()) {
            throw new AiFailure('connection_inactive');
        }
        if (! ClientPackage::includesAiFood($request->client_id, $request->trainer_id)) {
            throw new AiFailure('premium_required', 'denied', 'AI calorie estimates need an active premium package.');
        }

        // Catalog matching happens on the server after the photo is read, so the model is not billed for the food list.
        return ['data' => ['task' => 'meal photo']];
    }

    public function instructions(): string
    {
        return FoodMatch::instructions();
    }

    public function validate(array $output, array $context, AiRequest $request, bool $draft): array
    {
        if ($draft) {
            $output = $this->repairDraft($output, $request);
        }
        if ($draft && ($output['candidates'] ?? null) === []) {
            throw AiFailure::invalid('No food was recognised in the photo. Log the meal manually.');
        }
        $data = $this->check($output, [
            'candidates' => 'required|array|min:1|max:15', 'candidates.*.name' => 'required|string|max:120', 'candidates.*.food_id' => 'nullable|string',
            'candidates.*.servings' => 'required|numeric|between:0.1,20', 'candidates.*.portion_description' => 'nullable|string|max:100',
            'candidates.*.kcal' => 'nullable|numeric|between:0,3000', 'candidates.*.protein_g' => 'nullable|numeric|between:0,300',
            'candidates.*.carbs_g' => 'nullable|numeric|between:0,500', 'candidates.*.fat_g' => 'nullable|numeric|between:0,300',
            'candidates.*.confidence' => 'required|numeric|between:0,1', 'uncertainty_note' => 'nullable|string|max:500',
        ]);
        $ids = collect($data['candidates'])->pluck('food_id')->filter()->unique();
        if ($ids->count() !== $this->foods($request)->whereIn('id', $ids)->count()) {
            throw AiFailure::invalid('Invalid draft: a food is not in the catalog.');
        }

        return $data;
    }

    public function publish(AiRequest $request, array $output, array $decision, User $reviewer): ?Model
    {
        abort_if(empty($decision['meal_type']) || empty($decision['eaten_on']), 422, 'Choose the meal and date.');
        $ids = collect($output['candidates'])->pluck('food_id')->filter()->unique();
        $foods = $this->foods($request)->whereIn('id', $ids)->get()->keyBy('id');
        if ($foods->count() !== $ids->count()) {
            throw AiFailure::invalid('A selected food is no longer available.');
        }
        $items = array_map(function ($c) use ($foods) {
            $food = $foods->get($c['food_id'] ?? '');
            $scale = fn ($v) => $v === null ? null : round($v * $c['servings'], 1);
            if ($food) {
                return ['food_id' => $food->id, 'name' => $food->name, 'serving_label' => $food->serving_label, 'servings' => (float) $c['servings'],
                    'kcal' => $scale($food->kcal), 'protein_g' => $scale($food->protein_g), 'carbs_g' => $scale($food->carbs_g),
                    'fat_g' => $scale($food->fat_g), 'source' => $food->source];
            }

            return ['food_id' => null, 'name' => $c['name'], 'serving_label' => $c['portion_description'] ?? 'estimated portion',
                'servings' => (float) $c['servings'], 'kcal' => $c['kcal'] ?? null, 'protein_g' => $c['protein_g'] ?? null,
                'carbs_g' => $c['carbs_g'] ?? null, 'fat_g' => $c['fat_g'] ?? null, 'source' => 'AI photo estimate, confirmed by trainee'];
        }, $output['candidates']);

        return Meal::create(['client_id' => $request->client_id, 'meal_type' => $decision['meal_type'], 'eaten_on' => $decision['eaten_on'], 'items' => $items]);
    }

    private function repairDraft(array $output, AiRequest $request): array
    {
        return FoodMatch::draft($output, $this->foods($request)->orderBy('name')->limit(300)
            ->get(['id', 'name', 'serving_label', 'kcal', 'protein_g', 'carbs_g', 'fat_g']));
    }

    public function labels(AiRequest $request, array $output): array
    {
        return $this->preview($request)->pluck('name', 'id')->all();
    }

    public function catalogPreview(AiRequest $request): array
    {
        return $this->preview($request)->keyBy('id')->all();
    }

    /** Module instances are request-local; labels and nutrient previews share one fresh database read. */
    private function preview(AiRequest $request): Collection
    {
        if ($this->previewFoods === null || $this->previewUser !== (string) $request->user_id) {
            $this->previewUser = (string) $request->user_id;
            $this->previewFoods = $this->foods($request)->orderBy('name')->limit(300)
                ->get(['id', 'name', 'serving_label', 'kcal', 'protein_g', 'carbs_g', 'fat_g']);
        }

        return $this->previewFoods;
    }
}
