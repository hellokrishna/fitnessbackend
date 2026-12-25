<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\CoachingScope;
use App\Domain\FitnessWorkspace;
use App\Domain\WeeklyRoutine;
use App\Models\ClientProfile;
use App\Models\Habit;
use App\Models\HabitLog;
use App\Models\Meal;
use App\Models\PersonalRoutine;
use App\Models\Workout;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PersonalRoutineController extends Controller
{
    public function overview(Request $request)
    {
        return FitnessWorkspace::summary(Access::client($request->user()));
    }

    public function index(Request $request)
    {
        return PersonalRoutine::where('client_id', Access::client($request->user())->id)->where('archived', false)->latest()->limit(50)->get();
    }

    public function store(Request $request)
    {
        $client = Access::client($request->user());
        $data = $request->validate(['name' => 'required|string|max:120', 'start_date' => 'required|date_format:Y-m-d',
            'weeks' => 'required|integer|between:1,12', 'request_key' => 'required|string|max:64', 'days' => 'required|array|min:1|max:7']);
        abort_if($data['start_date'] < now($client->timezone)->toDateString() || $data['start_date'] > now($client->timezone)->addYear()->toDateString(), 422, 'Choose a future start date.');
        $days = WeeklyRoutine::prepare($client, $data, $data['start_date']);

        return DB::transaction(function () use ($client, $data, $days) {
            ClientProfile::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $routine = PersonalRoutine::where('client_id', $client->id)->where('request_key', $data['request_key'])->first();
            if ($routine) {
                return response()->json(['routine' => $routine, 'created' => 0, 'existing' => 0, 'retried' => true]);
            }
            $routine = PersonalRoutine::create(['client_id' => $client->id, 'name' => $data['name'], 'days' => $days, 'request_key' => $data['request_key']]);

            return response()->json(['routine' => $routine] + WeeklyRoutine::schedule($client, $routine, $data['start_date'], $data['weeks']), 201);
        });
    }

    public function schedule(Request $request, string $id)
    {
        $client = Access::client($request->user());
        $data = $request->validate(['start_date' => 'required|date_format:Y-m-d', 'weeks' => 'required|integer|between:1,12']);
        $routine = PersonalRoutine::where('client_id', $client->id)->where('archived', false)->findOrFail($id);

        return response()->json(WeeklyRoutine::schedule($client, $routine, $data['start_date'], $data['weeks']));
    }

    public function archive(Request $request, string $id)
    {
        PersonalRoutine::where('client_id', Access::client($request->user())->id)->findOrFail($id)->update(['archived' => true]);

        return response()->noContent();
    }

    public function reminderSettings(Request $request)
    {
        $client = Access::client($request->user());
        if ($request->isMethod('POST')) {
            $client->update($request->validate(['workout_reminders_enabled' => 'required|boolean', 'workout_reminder_time' => 'nullable|date_format:H:i']));
        }

        return ['workout_reminders_enabled' => $client->workout_reminders_enabled ?? true,
            'workout_reminder_time' => $client->workout_reminder_time ?? sprintf('%02d:00', config('nexis.workout_reminder_hour')),
            'timezone' => $client->timezone];
    }

    public function workoutReminder(Request $request, string $id)
    {
        $client = Access::client($request->user());
        $workout = Workout::where('client_id', $client->id)->findOrFail($id);
        abort_unless(in_array($workout->status, ['scheduled', 'missed'], true), 409, 'Only upcoming workouts can be changed.');
        $workout->update($request->validate(['reminder_time' => 'present|nullable|date_format:H:i', 'reminder_disabled' => 'required|boolean']));

        return $workout;
    }

    public function activity(Request $request)
    {
        $client = Access::client($request->user());
        $today = now($client->timezone)->toDateString();
        $activity = [];
        $empty = ['workout' => 0, 'food' => 0, 'habit' => 0];
        foreach (Workout::where('client_id', $client->id)->whereIn('status', ['completed', 'partial'])->whereNotNull('completed_at')
            ->select(['id', 'completed_at'])->lazyById(500) as $workout) {
            $key = $workout->completed_at->copy()->setTimezone($client->timezone)->toDateString();
            if ($key <= $today) {
                $activity[$key] ??= $empty;
                $activity[$key]['workout']++;
            }
        }
        foreach (Meal::where('client_id', $client->id)->whereDate('eaten_on', '<=', $today)->selectRaw('eaten_on, count(*) as total')->groupBy('eaten_on')->get() as $meal) {
            $key = $meal->eaten_on->toDateString();
            $activity[$key] ??= $empty;
            $activity[$key]['food'] = (int) $meal->total;
        }
        $rel = CoachingScope::activeRelationship($request->user());
        $habits = $rel && CoachingScope::enabled($rel->trainer, 'client.habit_tracking');
        if ($habits) {
            foreach (HabitLog::whereIn('habit_id', Habit::where('relationship_id', $rel->id)->select('id'))
                ->where('status', 'complete')->whereDate('logged_on', '<=', $today)->selectRaw('logged_on, count(*) as total')->groupBy('logged_on')->get() as $log) {
                $key = Carbon::parse($log->logged_on)->toDateString();
                $activity[$key] ??= $empty;
                $activity[$key]['habit'] = (int) $log->total;
            }
        }

        return ['today' => $today, 'activity' => (object) $activity, 'habitsEnabled' => (bool) $habits, 'workoutLimited' => false, 'mealsLimited' => false];
    }
}

