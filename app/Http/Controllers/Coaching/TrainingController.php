<?php

namespace App\Http\Controllers\Coaching;

use App\Domain\Access;
use App\Domain\Coaching;
use App\Domain\CoachingScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\TrainerController;
use App\Models\Assignment;
use App\Models\Exercise;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\Workout;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Program builder extras, assignment lifecycle and exercise analytics. */
class TrainingController extends Controller
{
    private const ANALYTICS = 'progress.advanced_analytics';

    // ---- program builder ----

    /** The normal program save, plus the warm-up / main / cool-down flag on each exercise. */
    public function saveProgram(Request $request, ?string $id = null)
    {
        $request->validate([
            'days' => 'required|array', 'days.*.day_offset' => 'required|integer',
            'days.*.exercises' => 'present|array', 'days.*.exercises.*.phase' => 'nullable|in:warmup,main,cooldown',
        ]);
        // Same day order as the program save: by day number.
        $phases = collect($request->input('days'))->sortBy('day_offset')->values()
            ->map(fn ($d) => array_map(fn ($e) => $e['phase'] ?? 'main', array_values($d['exercises'])));

        return DB::transaction(function () use ($request, $id, $phases) {
            $program = app(TrainerController::class)->saveProgram($request, $id);
            $program->update(['days' => collect($program->days)->values()->map(function ($day, $di) use ($phases) {
                foreach ($day['exercises'] as $i => $exercise) {
                    $day['exercises'][$i]['phase'] = $phases[$di][$i] ?? 'main';
                }

                return $day;
            })->all()]);

            return $program;
        });
    }

    public function cloneProgram(Request $request, string $id)
    {
        $trainer = Access::trainer($request->user());
        $source = Program::where('trainer_id', $trainer->id)->findOrFail($id);

        return Program::create([
            'trainer_id' => $trainer->id, 'name' => Str::limit($source->name, 110, '').' (copy)',
            'description' => $source->description, 'progression' => $source->progression, 'days' => $source->days,
        ]);
    }

    /** Create a typed workout and publish it to this trainee in one transaction. */
    public function assignCustom(Request $request, string $id)
    {
        $rel = CoachingScope::trainerClient($request->user(), $id);
        $data = $request->validate([
            'name' => 'required|string|max:100', 'description' => 'nullable|string|max:2000',
            'start_date' => 'required|date_format:Y-m-d', 'weeks' => 'required|integer|between:1,12',
            'exercises' => 'required|array|min:1|max:20', 'exercises.*' => 'required|array',
            'exercises.*.exercise_id' => 'nullable|string|max:64',
            'exercises.*.custom_name' => 'nullable|string|max:120',
            'exercises.*.tracking_type' => 'nullable|in:strength,time,distance',
            'exercises.*.equipment' => 'nullable|string|max:60',
        ]);
        $start = Carbon::parse($data['start_date'], $rel->client->timezone);
        abort_if($start->toDateString() < now($rel->client->timezone)->toDateString() || $start->copy()->addWeeks($data['weeks'] - 1)->gt(now($rel->client->timezone)->addYear()->endOfDay()), 422, 'Choose workout dates within the next year.');

        return DB::transaction(function () use ($request, $rel, $data, $start) {
            $exercises = array_values($request->input('exercises'));
            foreach ($exercises as &$exercise) {
                $name = trim($exercise['custom_name'] ?? '');
                if ($name !== '') {
                    abort_if(! empty($exercise['exercise_id']), 422, 'Choose a library exercise or enter a custom name.');
                    $type = $exercise['tracking_type'] ?? 'strength';
                    $item = Exercise::firstOrCreate([
                        'trainer_id' => $rel->trainer_id, 'name' => $name, 'tracking_type' => $type,
                        'equipment' => $exercise['equipment'] ?? null, 'status' => 'published',
                    ], ['category' => $type === 'strength' ? 'strength' : ($type === 'time' ? 'cardio' : 'other')]);
                    $exercise['exercise_id'] = $item->id;
                }
                abort_if(empty($exercise['exercise_id']), 422, 'Add an exercise name.');
            }
            unset($exercise);
            $request->merge([
                'progression' => 'calendar',
                'days' => array_map(fn ($week) => ['title' => $data['name'], 'day_offset' => $week * 7, 'exercises' => $exercises], range(0, $data['weeks'] - 1)),
            ]);
            $program = $this->saveProgram($request)->fresh();

            return response()->json(Coaching::assign($program, $rel, $start), 201);
        });
    }

    public function assignments(Request $request, string $id)
    {
        $rel = CoachingScope::trainerClient($request->user(), $id);

        return Assignment::where('relationship_id', $rel->id)->latest()->get()->map(function ($a) {
            $start = $a->start_date->copy()->startOfDay();

            return $a->toArray() + [
                'remaining' => Workout::where('assignment_id', $a->id)->whereIn('status', ['scheduled', 'in_progress'])->count(),
                'total' => Workout::where('assignment_id', $a->id)->count(),
                'days' => Workout::where('assignment_id', $a->id)->orderBy('sequence_index')->get()->map(fn ($w) => [
                    'id' => $w->id, 'title' => $w->title, 'status' => $w->status, 'scheduled_date' => $w->scheduled_date->toDateString(),
                    'day_offset' => (int) $start->diffInDays($w->scheduled_date->copy()->startOfDay()),
                    'exercises' => $w->exercises,
                ])->all(),
            ];
        });
    }

    public function assignmentAction(Request $request, string $id)
    {
        $trainer = Access::trainer($request->user());
        $assignment = Assignment::whereIn('relationship_id', Relationship::where('trainer_id', $trainer->id)->where('status', 'active')->select('id'))->findOrFail($id);
        $data = $request->validate([
            'action' => 'required|in:pause,resume,cancel,customize',
            'days' => 'required_if:action,customize|array', 'days.*.day_offset' => 'required|integer|between:0,365',
            'days.*.exercises' => 'required|array', 'days.*.exercises.*.sets' => 'required|integer|between:1,12',
            'days.*.exercises.*.reps' => 'nullable|string|max:20', 'days.*.exercises.*.load' => 'nullable|numeric|between:0,1000',
            'days.*.exercises.*.set_targets' => 'nullable|array|max:12',
            'days.*.exercises.*.set_targets.*.reps' => 'nullable|string|max:20',
            'days.*.exercises.*.set_targets.*.load' => 'nullable|numeric|between:0,1000',
        ]);
        $rel = Relationship::findOrFail($assignment->relationship_id);

        if ($data['action'] === 'customize') {
            Coaching::retargetAssignment($assignment, $data['days']);
            Access::audit($request->user(), 'assignment.customize', $assignment);
            Access::notify($rel->client->user_id, "Your trainer updated {$assignment->name}", '/client/today');

            return $assignment->fresh();
        }

        Coaching::changeAssignment($assignment, $data['action'], $rel->client->timezone);
        Access::audit($request->user(), "assignment.{$data['action']}", $assignment);
        Access::notify($rel->client->user_id, "Your program {$assignment->name} was ".['pause' => 'paused', 'resume' => 'resumed', 'cancel' => 'cancelled'][$data['action']], '/client/today');

        return $assignment;
    }

    // ---- exercise history and personal bests ----

    public function clientAnalytics(Request $request)
    {
        $client = Access::client($request->user());
        CoachingScope::clientFeature($request->user(), self::ANALYTICS);

        return $this->analytics($request, Workout::where('client_id', $client->id), $client->timezone);
    }

    public function personalAnalytics(Request $request)
    {
        $client = Access::client($request->user());

        return $this->analytics($request, Workout::where('client_id', $client->id)->whereNull('relationship_id'), $client->timezone);
    }

    public function trainerAnalytics(Request $request, string $id)
    {
        $rel = CoachingScope::trainerClient($request->user(), $id, self::ANALYTICS);

        // A trainer only sees results of workouts they prescribed.
        return $this->analytics($request, Workout::where('relationship_id', $rel->id), $rel->client->timezone);
    }

    /** Built from logged, completed sets only. Different load units are kept as separate series. */
    private function analytics(Request $request, $query, string $timezone): array
    {
        $days = (int) ($request->validate(['days' => 'nullable|integer|between:1,3650'])['days'] ?? 0);
        $cutoff = $days ? now($timezone)->subDays($days)->toDateString() : null;
        $series = [];
        foreach ($query->with('logs')->whereHas('logs')->orderBy('scheduled_date')->get() as $workout) {
            $date = $workout->completed_at?->copy()->setTimezone($timezone)->toDateString() ?? $workout->scheduled_date->toDateString();
            if ($cutoff && $date < $cutoff) {
                continue;
            }
            foreach ($workout->logs->where('status', 'completed') as $log) {
                $spec = $workout->exercises[$log->exercise_index] ?? null;
                if (! $spec) {
                    continue;
                }
                $type = $spec['tracking_type'];
                $unit = match ($type) {
                    'strength' => $log->load === null ? 'reps' : $log->load_unit,
                    'time' => 'seconds',
                    default => 'metres',
                };
                $key = $spec['exercise_id'].'|'.$unit;
                $series[$key] ??= ['key' => $key, 'name' => $spec['name'], 'tracking_type' => $type, 'unit' => $unit, 'sessions' => []];
                $value = (float) match ($type) {
                    'strength' => $log->load ?? $log->reps,
                    'time' => $log->duration_seconds,
                    default => $log->distance_meters,
                };
                $row = $series[$key]['sessions'][$workout->id] ?? ['date' => $date, 'sets' => 0, 'best' => 0, 'best_reps' => null, 'total' => 0];
                $row['sets']++;
                if ($value > $row['best'] || ($value == $row['best'] && $log->reps > $row['best_reps'])) {
                    $row['best'] = $value;
                    $row['best_reps'] = $type === 'strength' ? $log->reps : null;
                }
                // Loaded strength work totals load x reps; everything else totals its own measure.
                $row['total'] += $type === 'strength' && $log->load !== null ? $value * (int) $log->reps : $value;
                $series[$key]['sessions'][$workout->id] = $row;
            }
        }

        return collect($series)->map(function ($s) {
            $sessions = collect($s['sessions'])->sortBy('date')->values();
            $best = $sessions->sortByDesc('best')->first();
            $total = $sessions->sortByDesc('total')->first();

            return ['sessions' => $sessions->all(),
                'personal_best' => ['value' => $best['best'], 'reps' => $best['best_reps'], 'date' => $best['date']],
                'best_total' => ['value' => round($total['total'], 2), 'date' => $total['date']],
            ] + $s;
        })->sortBy('name')->values()->all();
    }
}
