<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Coaching;
use App\Domain\FitnessWorkspace;
use App\Domain\PersonalMeals;
use App\Domain\PersonalTraining;
use App\Models\ClientProfile;
use App\Models\Machine;
use App\Models\Meal;
use App\Models\PersonalMealPlan;
use App\Models\Workout;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PersonalTrainingController extends Controller
{
    public function library(Request $request)
    {
        Access::client($request->user());
        $data = $request->validate(['q' => 'nullable|string|max:100', 'equipment' => 'nullable|string|max:80', 'machine_id' => 'nullable|string|max:64', 'machine_q' => 'nullable|string|max:100']);
        $q = $data['q'] ?? '';
        $machines = Machine::whereNull('trainer_id')->where('status', 'published');
        $exercises = PersonalTraining::catalog()
            ->when($q, fn ($query) => $query->where(fn ($w) => $w->where('name', 'like', "%$q%")->orWhere('muscle_group', 'like', "%$q%")))
            ->when($data['equipment'] ?? null, fn ($query, $equipment) => $query->where('equipment', $equipment))
            ->when($data['machine_id'] ?? null, function ($query, $id) use ($machines) {
                $machine = (clone $machines)->findOrFail($id);
                $query->whereIn('id', $machine->exercises()->select('exercises.id'));
            });

        return [
            'exercises' => $exercises->orderBy('name')->paginate(36),
            'equipment' => PersonalTraining::catalog()->whereNotNull('equipment')->distinct()->orderBy('equipment')->pluck('equipment'),
            'machines' => $machines->when($data['machine_q'] ?? null, fn ($query, $term) => $query->where('name', 'like', "%$term%"))->orderBy('name')->limit(150)->get(),
        ];
    }

    public function create(Request $request)
    {
        $client = Access::client($request->user());

        return response()->json(PersonalTraining::create($client, PersonalTraining::prepare($client, $request->all())), 201);
    }

    public function update(Request $request, string $id)
    {
        $client = Access::client($request->user());
        $data = $request->validate(['action' => 'required|in:reschedule,cancel,edit', 'scheduled_date' => 'required_if:action,reschedule|date_format:Y-m-d', 'day' => 'required_if:action,edit|array']);

        return DB::transaction(function () use ($client, $data, $id) {
            ClientProfile::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $workout = Workout::where('client_id', $client->id)->whereNull('relationship_id')->whereNull('assignment_id')->lockForUpdate()->findOrFail($id);
            abort_unless(in_array($workout->status, ['scheduled', 'missed'], true) && ! $workout->logs()->exists() && ! $workout->started_at, 409, 'Only unstarted personal workouts can be changed.');
            if ($data['action'] === 'cancel') {
                $workout->update(['status' => 'cancelled']);
            } elseif ($data['action'] === 'edit') {
                $day = PersonalTraining::prepare($client, ['days' => [$data['day']]])[0];
                $this->assertRoutineDate($workout, $day['scheduled_date']);
                $workout->update($day + ['status' => 'scheduled']);
            } else {
                $today = now($client->timezone)->toDateString();
                abort_if($data['scheduled_date'] < $today || $data['scheduled_date'] > now($client->timezone)->addYear()->toDateString(), 422, 'Choose a future date within one year.');
                $this->assertRoutineDate($workout, $data['scheduled_date']);
                $workout->update(['scheduled_date' => $data['scheduled_date'], 'status' => 'scheduled']);
            }

            return $workout->fresh();
        });
    }

    private function assertRoutineDate(Workout $workout, string $date): void
    {
        abort_if($workout->routine_id && Workout::where('routine_id', $workout->routine_id)->whereDate('scheduled_date', $date)->whereKeyNot($workout->id)->exists(), 409, 'There is already a session from this routine on that date.');
    }

    public function calendar(Request $request)
    {
        $client = Access::client($request->user());
        $data = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'days' => 'nullable|integer|between:1,31', 'kind' => 'nullable|in:all,workouts,meals']);
        $from = $data['from'] ?? now($client->timezone)->startOfWeek()->toDateString();
        $to = Carbon::parse($from)->addDays(($data['days'] ?? 31) - 1)->toDateString();
        $kind = $data['kind'] ?? 'all';

        return [
            'workouts' => $kind === 'meals' ? [] : Workout::where('client_id', $client->id)->whereBetween('scheduled_date', [$from, $to])
                ->where('status', '!=', 'cancelled')->where(fn ($q) => $q->whereIn('status', Coaching::DONE)
                    ->orWhereIn('id', FitnessWorkspace::activeWorkouts($client)->select('id')))
                ->orderBy('scheduled_date')->orderBy('sequence_index')->get(),
            'meals' => $kind === 'workouts' ? [] : PersonalMealPlan::where('client_id', $client->id)->whereBetween('planned_on', [$from, $to])->orderBy('planned_on')->get(),
        ];
    }
    public function meal(Request $request)
    {
        $client = Access::client($request->user());
        $meals = PersonalMeals::prepare($client, ['meals' => [$request->all()]]);

        return response()->json(PersonalMeals::create($client, $meals)[0], 201);
    }

    public function logMeal(Request $request, string $id)
    {
        $client = Access::client($request->user());

        $data = $request->validate(['servings' => 'nullable|array|max:30', 'servings.*' => 'required|numeric|between:0,50']);

        return DB::transaction(function () use ($client, $id, $data) {
            $plan = PersonalMealPlan::where('client_id', $client->id)->lockForUpdate()->findOrFail($id);
            abort_if($plan->logged_at, 409, 'This planned meal has already been logged.');
            abort_if($plan->planned_on->toDateString() > now($client->timezone)->toDateString(), 422, 'This meal is planned for a future date.');
            $items = $plan->items;
            if (isset($data['servings'])) {
                abort_unless(array_is_list($data['servings']) && count($data['servings']) === count($items), 422, 'Review each food portion.');
                $actual = [];
                foreach ($items as $i => $item) {
                    $servings = (float) $data['servings'][$i];
                    if ($servings <= 0) {
                        continue;
                    }
                    $ratio = $servings / max(0.1, (float) $item['servings']);
                    foreach (['kcal', 'protein_g', 'carbs_g', 'fat_g'] as $metric) {
                        if (isset($item[$metric])) {
                            $item[$metric] = round($item[$metric] * $ratio, 1);
                        }
                    }
                    $item['servings'] = $servings;
                    $actual[] = $item;
                }
                abort_unless($actual, 422, 'Enter the portion you actually ate, or remove this meal plan.');
                $items = $actual;
            }
            $meal = Meal::create(['client_id' => $client->id, 'eaten_on' => $plan->planned_on, 'meal_type' => $plan->meal_type, 'items' => $items]);
            $plan->update(['meal_id' => $meal->id, 'logged_at' => now()]);

            return $meal;
        });
    }

    public function removeMeal(Request $request, string $id)
    {
        $client = Access::client($request->user());
        PersonalMealPlan::where('client_id', $client->id)->findOrFail($id)->delete();

        return response()->noContent();
    }
}

