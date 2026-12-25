<?php

namespace App\Domain;

use App\Models\Assignment;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\Workout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Coaching
{
    public const DONE = ['completed', 'partial', 'skipped', 'cancelled', 'missed'];

    /** Publishing copies the targets into each workout, so later program edits never rewrite history. */
    public static function assign(Program $program, Relationship $rel, Carbon $start, ?array $overrides = null): Assignment
    {
        return DB::transaction(function () use ($program, $rel, $start, $overrides) {
            $existing = Assignment::where('relationship_id', $rel->id)->where('program_id', $program->id)
                ->where('program_version', $program->version)->whereDate('start_date', $start)->whereIn('status', ['active', 'paused'])->first();
            if ($existing) {
                return $existing; // repeated submit
            }
            $assignment = Assignment::create([
                'relationship_id' => $rel->id, 'program_id' => $program->id, 'program_version' => $program->version,
                'name' => $program->name, 'progression' => $program->progression, 'start_date' => $start,
                'meals' => collect($program->days)->filter(fn ($d) => ! empty($d['meals']))->map(fn ($d) => [
                    'date' => $start->copy()->addDays($d['day_offset'])->toDateString(), 'items' => $d['meals'],
                ])->values()->all(),
            ]);
            foreach (array_values($program->days) as $i => $day) {
                if (empty($day['exercises'])) {
                    continue; // a rest day that only has meals
                }
                Workout::create([
                    'assignment_id' => $assignment->id, 'relationship_id' => $rel->id, 'client_id' => $rel->client_id,
                    'sequence_index' => $i, 'title' => $day['title'],
                    'exercises' => self::withTargets($day['exercises'], self::dayTargets($overrides, $day['day_offset'])),
                    'scheduled_date' => $start->copy()->addDays($day['day_offset']),
                ]);
            }
            Access::notify($rel->client->user_id, "New program published: {$program->name}", '/client/today');

            return $assignment;
        });
    }

    /** Changes sets, reps and load on workouts this trainee has not finished. */
    public static function retargetAssignment(Assignment $assignment, array $overrides): void
    {
        DB::transaction(function () use ($assignment, $overrides) {
            $start = Carbon::parse($assignment->start_date)->startOfDay();
            foreach (Workout::where('assignment_id', $assignment->id)->whereIn('status', ['scheduled', 'in_progress', 'missed', 'skipped'])->get() as $workout) {
                $offset = (int) $start->diffInDays($workout->scheduled_date->copy()->startOfDay());
                $targets = self::dayTargets($overrides, $offset);
                if (! $targets) {
                    continue;
                }
                $workout->update(['exercises' => self::withTargets($workout->exercises, $targets, $workout)]);
            }
        });
    }

    private static function dayTargets(?array $overrides, int $offset): ?array
    {
        if (! $overrides) {
            return null;
        }

        return collect($overrides)->firstWhere('day_offset', $offset)['exercises'] ?? null;
    }

    /**
     * Keep set count and overall reps/load in step with optional per-set targets (drop sets, pyramids).
     *
     * @param  array<string, mixed>  $exercise
     * @return array<string, mixed>
     */
    public static function syncSetTargets(array $exercise): array
    {
        $rows = $exercise['set_targets'] ?? null;
        if (! is_array($rows) || $rows === []) {
            unset($exercise['set_targets']);

            return $exercise;
        }

        $rows = array_values($rows);
        abort_if(count($rows) < 1 || count($rows) > 12, 422, 'An exercise needs between 1 and 12 sets.');
        $exercise['set_targets'] = array_map(function ($row) {
            abort_unless(is_array($row), 422, 'Each set needs its own reps and load.');

            return [
                'reps' => isset($row['reps']) && $row['reps'] !== '' && $row['reps'] !== null ? (string) $row['reps'] : null,
                'load' => array_key_exists('load', $row) && $row['load'] !== null && $row['load'] !== '' ? (float) $row['load'] : null,
                'duration_seconds' => isset($row['duration_seconds']) && $row['duration_seconds'] !== '' && $row['duration_seconds'] !== null ? (int) $row['duration_seconds'] : null,
                'distance_meters' => isset($row['distance_meters']) && $row['distance_meters'] !== '' && $row['distance_meters'] !== null ? (int) $row['distance_meters'] : null,
            ];
        }, $rows);
        $exercise['sets'] = count($exercise['set_targets']);
        $first = $exercise['set_targets'][0];
        $exercise['reps'] = $exercise['reps'] ?? $first['reps'];
        if (! array_key_exists('load', $exercise) || $exercise['load'] === null) {
            $exercise['load'] = $first['load'];
        }

        return $exercise;
    }

    /** New sets / reps / load per exercise, in order. Sets already logged cannot be removed. */
    public static function withTargets(array $exercises, ?array $targets, ?Workout $workout = null): array
    {
        if (! $targets) {
            return $exercises;
        }
        abort_unless(count($targets) === count($exercises), 422, 'This workout has changed. Reload and try again.');

        return collect($exercises)->map(function ($exercise, $i) use ($targets, $workout) {
            $new = $targets[$i];
            if ($workout) {
                $logged = $workout->logs()->where('exercise_index', $i)->max('set_index');
                abort_if($logged !== null && (int) $new['sets'] <= $logged, 422, "{$exercise['name']} already has ".($logged + 1).' sets logged.');
            }
            $reps = $new['reps'] ?? null;
            $load = array_key_exists('load', $new) ? $new['load'] : ($exercise['load'] ?? null);
            $changed = $reps !== ($exercise['reps'] ?? null) || $load != ($exercise['load'] ?? null);
            $merged = array_merge($exercise, ['sets' => (int) $new['sets'], 'reps' => $reps, 'load' => $load],
                $changed ? ['adjusted' => true] : []);
            if (array_key_exists('set_targets', $new)) {
                $merged['set_targets'] = $new['set_targets'];
            } elseif (! empty($exercise['set_targets'])) {
                $rows = array_values($exercise['set_targets']);
                $sets = (int) $new['sets'];
                while (count($rows) < $sets) {
                    $rows[] = $rows === [] ? ['reps' => $reps, 'load' => $load] : $rows[array_key_last($rows)];
                }
                $merged['set_targets'] = array_slice($rows, 0, $sets);
                $changed = true;
            }

            return self::syncSetTargets($merged + ($changed ? ['adjusted' => true] : []));
        })->all();
    }

    /**
     * Pause, resume or cancel. Logged results are never touched. Resuming moves the sessions that
     * were still ahead by the length of the pause, so they are not instantly counted as missed.
     */
    public static function changeAssignment(Assignment $assignment, string $action, string $timezone): void
    {
        DB::transaction(function () use ($assignment, $action, $timezone) {
            $current = Assignment::lockForUpdate()->findOrFail($assignment->id);
            $allowed = ['active' => ['pause', 'cancel'], 'paused' => ['resume', 'cancel']];
            abort_unless(in_array($action, $allowed[$current->status] ?? [], true), 409, 'That change is not allowed for this program.');

            if ($action === 'pause') {
                $assignment->update(['status' => 'paused', 'paused_at' => now()]);
            } elseif ($action === 'cancel') {
                $assignment->update(['status' => 'cancelled', 'paused_at' => null]);
                Workout::where('assignment_id', $assignment->id)->whereIn('status', ['scheduled', 'in_progress'])->update(['status' => 'cancelled']);
            } else {
                $pausedOn = Carbon::parse($current->paused_at)->setTimezone($timezone)->startOfDay();
                $days = (int) $pausedOn->diffInDays(Carbon::now($timezone)->startOfDay());
                if ($days > 0) {
                    foreach (Workout::where('assignment_id', $assignment->id)->where('status', 'scheduled')
                        ->whereDate('scheduled_date', '>=', $pausedOn->toDateString())->get() as $workout) {
                        $workout->update(['scheduled_date' => $workout->scheduled_date->copy()->addDays($days)]);
                    }
                }
                // Meals still ahead move with the workouts.
                $meals = collect($assignment->meals)->map(fn ($m) => $days > 0 && $m['date'] >= $pausedOn->toDateString()
                    ? ['date' => Carbon::parse($m['date'])->addDays($days)->toDateString()] + $m : $m)->all();
                $assignment->update(['status' => 'active', 'paused_at' => null, 'meals' => $meals]);
            }
        });
    }

    public static function isAvailable(Workout $workout, string $timezone): bool
    {
        if (in_array($workout->status, self::DONE, true)) {
            return false;
        }
        if ($workout->relationship_id === null && $workout->assignment_id === null) {
            return $workout->status === 'in_progress' || $workout->scheduled_date->toDateString() <= Carbon::now($timezone)->toDateString();
        }
        $assignment = $workout->assignment;
        if (! $assignment || $assignment->status !== 'active') {
            return false;
        }
        if ($workout->released_at || $workout->status === 'in_progress') {
            return true;
        }
        if ($assignment->progression === 'calendar') {
            return $workout->scheduled_date->toDateString() <= Carbon::now($timezone)->toDateString();
        }

        return ! Workout::where('assignment_id', $assignment->id)->where('sequence_index', '<', $workout->sequence_index)
            ->whereNotIn('status', self::DONE)->exists();
    }

    public static function markMissed(): int
    {
        $cutoff = now()->subDays(config('nexis.missed_grace_days'))->toDateString();

        // Alerts are sent separately, as soon as the day ends (Reminders::missedWorkouts).
        return Workout::where('status', 'scheduled')->whereNull('released_at')->where('scheduled_date', '<', $cutoff)
            ->where(fn ($q) => $q->whereNull('assignment_id')->orWhereHas('assignment', fn ($a) => $a->where('progression', 'calendar')->where('status', 'active')))
            ->update(['status' => 'missed']);
    }
}
