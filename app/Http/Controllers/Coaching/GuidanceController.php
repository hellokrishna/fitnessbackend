<?php

namespace App\Http\Controllers\Coaching;

use App\Domain\Access;
use App\Domain\CoachingScope;
use App\Domain\Entitlements\FeatureEvaluator;
use App\Http\Controllers\Controller;
use App\Models\Food;
use App\Models\MealTemplate;
use App\Models\MealTemplateAssignment;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Trainer meal guidance templates. Assigned copies are snapshots, so later edits never rewrite what a client was given. */
class GuidanceController extends Controller
{
    private const KEY = 'nutrition.meal_templates';

    private function trainer(Request $request): TrainerProfile
    {
        $trainer = Access::trainer($request->user());
        app(FeatureEvaluator::class)->require($trainer, self::KEY);

        return $trainer;
    }

    public function index(Request $request)
    {
        $trainer = $this->trainer($request);

        return [
            'templates' => MealTemplate::where('trainer_id', $trainer->id)->orderBy('name')->get(),
            'foods' => Food::where('status', 'published')
                ->where(fn ($q) => $q->whereNull('owner_user_id')->orWhere('owner_user_id', $request->user()->id))
                ->orderBy('name')->limit(500)->get(['id', 'name', 'serving_label', 'category', 'kcal', 'image_path']),
            'assignments' => MealTemplateAssignment::where('status', 'active')
                ->whereIn('relationship_id', Relationship::where('trainer_id', $trainer->id)->where('status', 'active')->select('id'))->latest()->get(),
        ];
    }

    public function save(Request $request, ?string $id = null)
    {
        $trainer = $this->trainer($request);
        $data = $request->validate([
            'name' => 'required|string|max:120', 'description' => 'nullable|string|max:2000',
            'sections' => 'required|array|min:1|max:12',
            'sections.*.title' => 'required|string|max:80', 'sections.*.guidance' => 'nullable|string|max:1500',
            'sections.*.time' => 'nullable|date_format:H:i',
            'sections.*.items' => 'nullable|array|max:15',
            'sections.*.items.*.name' => 'required|string|max:120',
            'sections.*.items.*.portion' => 'required|string|max:60',
            'sections.*.items.*.kcal' => 'nullable|numeric|between:0,5000',
            'sections.*.items.*.protein_g' => 'nullable|numeric|between:0,500',
            'sections.*.items.*.carbs_g' => 'nullable|numeric|between:0,1000',
            'sections.*.items.*.fat_g' => 'nullable|numeric|between:0,500',
            'sections.*.food_ids' => 'nullable|array|max:15', 'sections.*.food_ids.*' => 'string',
        ]);
        $ids = collect($data['sections'])->pluck('food_ids')->flatten()->filter()->unique();
        $foods = Food::whereIn('id', $ids)->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('owner_user_id')->orWhere('owner_user_id', $request->user()->id))
            ->get()->keyBy('id');
        abort_if($foods->count() !== $ids->count(), 422, 'A selected food is unavailable.');
        $data['sections'] = array_map(function ($section) use ($foods) {
            abort_if(empty($section['guidance']) && empty($section['items']) && empty($section['food_ids']), 422, 'Add foods or guidance to each meal.');
            $section['guidance'] = $section['guidance'] ?? '';
            $section['food_ids'] = array_values($section['food_ids'] ?? []);
            $section['foods'] = array_map(fn ($f) => $foods[$f]->name.' ('.$foods[$f]->serving_label.')', $section['food_ids']);

            return $section;
        }, array_values($data['sections']));

        if ($id) {
            return tap(MealTemplate::where('trainer_id', $trainer->id)->findOrFail($id))->update($data);
        }

        return MealTemplate::create($data + ['trainer_id' => $trainer->id]);
    }

    public function destroy(Request $request, string $id)
    {
        // Already-assigned snapshots stay with the client.
        MealTemplate::where('trainer_id', $this->trainer($request)->id)->findOrFail($id)->delete();

        return response()->noContent();
    }

    public function assign(Request $request, string $id)
    {
        $template = MealTemplate::where('trainer_id', $this->trainer($request)->id)->findOrFail($id);
        $data = $request->validate(['relationship_id' => 'required|string', 'note' => 'nullable|string|max:500']);
        $rel = CoachingScope::trainerClient($request->user(), $data['relationship_id'], self::KEY);

        return self::give($request->user(), $template, $rel, $data['note'] ?? null);
    }

    public function assignCustom(Request $request, string $id)
    {
        $rel = CoachingScope::trainerClient($request->user(), $id, self::KEY);
        $data = $request->validate(['note' => 'nullable|string|max:500']);

        return DB::transaction(function () use ($request, $rel, $data) {
            $template = $this->save($request);

            return response()->json(self::give($request->user(), $template, $rel, $data['note'] ?? null), 201);
        });
    }

    /** The client gets a snapshot, so later template edits do not change what they were given. */
    public static function give(User $by, MealTemplate $template, Relationship $rel, ?string $note = null): MealTemplateAssignment
    {
        $assignment = MealTemplateAssignment::updateOrCreate(
            ['relationship_id' => $rel->id, 'meal_template_id' => $template->id, 'status' => 'active'],
            ['snapshot' => $template->only(['name', 'description', 'sections']), 'note' => $note, 'acknowledged_at' => null],
        );
        Access::audit($by, 'meal_guidance.assigned', $assignment);
        Access::notify($rel->client->user_id, "Meal guidance from your trainer: {$template->name}", '/client/nutrition');

        return $assignment;
    }

    public function unassign(Request $request, string $id)
    {
        $trainer = $this->trainer($request);
        MealTemplateAssignment::whereIn('relationship_id', Relationship::where('trainer_id', $trainer->id)->where('status', 'active')->select('id'))
            ->findOrFail($id)->update(['status' => 'removed']);

        return response()->noContent();
    }

    public function clientIndex(Request $request)
    {
        $rel = CoachingScope::clientFeature($request->user(), self::KEY);

        return MealTemplateAssignment::where('relationship_id', $rel->id)->where('status', 'active')->latest()->get();
    }

    public function acknowledge(Request $request, string $id)
    {
        $rel = CoachingScope::clientFeature($request->user(), self::KEY);
        $assignment = MealTemplateAssignment::where('relationship_id', $rel->id)->where('status', 'active')->findOrFail($id);
        $assignment->update(['acknowledged_at' => $assignment->acknowledged_at ?? now()]);

        return $assignment;
    }
}
