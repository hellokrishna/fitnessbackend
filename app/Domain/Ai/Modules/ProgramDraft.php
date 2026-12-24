<?php

namespace App\Domain\Ai\Modules;

use App\Domain\Ai\AiFailure;
use App\Domain\Access;
use App\Models\AiRequest;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Shared by the modules whose approved draft becomes a new program. */
abstract class ProgramDraft extends Module
{
    protected const SCHEMA = 'Return JSON: {"name": string, "description": string, "progression": "sequential"|"calendar", '
        .'"days": [{"title": string, "day_offset": integer 0-365 unique, "exercises": [{"exercise_id": id from catalog, "name": exact catalog exercise name, "sets": 1-12, '
        .'"reps": string|null, "load": number|null, "load_unit": "kg"|"lb"|null, "duration_seconds": int|null, "distance_meters": int|null, '
        .'"rest_seconds": int 0-900|null, "notes": string|null}]}], "warnings": [string], "unmatched_terms": [string]}. '
        .'Copy exercise_id and name from the same catalog row. Never reuse one id for a different exercise. '
        .'Strength needs reps, time needs duration_seconds such as 30, distance needs distance_meters. Do not put a plank or other hold in reps. '
        .'Leave load null unless the history shows a logged load for that exercise, and never exceed it by more than 10 percent.';

    public function validate(array $output, array $context, AiRequest $request, bool $draft): array
    {
        $output = $this->normalize($output, $request);
        // Edited drafts come from the request, so the shape is not trusted until check() has run.
        foreach (is_array($output['days'] ?? null) ? $output['days'] : [] as $d => $day) {
            foreach (is_array($day['exercises'] ?? null) ? $day['exercises'] : [] as $i => $e) {
                if (is_int($e['reps'] ?? null)) {
                    $output['days'][$d]['exercises'][$i]['reps'] = (string) $e['reps'];
                }
            }
        }
        $data = $this->check($output, [
            'name' => 'required|string|max:120', 'description' => 'nullable|string|max:2000', 'progression' => 'required|in:calendar,sequential',
            'days' => 'required|array|min:1|max:14',
            'days.*.title' => 'required|string|max:100', 'days.*.day_offset' => 'required|integer|between:0,365|distinct',
            'days.*.exercises' => 'required|array|min:1|max:20',
            'days.*.exercises.*.exercise_id' => 'required|string',
            'days.*.exercises.*.sets' => 'required|integer|between:1,12',
            'days.*.exercises.*.reps' => 'nullable|string|max:20',
            'days.*.exercises.*.load' => 'nullable|numeric|between:0,1000',
            'days.*.exercises.*.load_unit' => 'nullable|in:kg,lb',
            'days.*.exercises.*.duration_seconds' => 'nullable|integer|between:1,36000',
            'days.*.exercises.*.distance_meters' => 'nullable|integer|between:1,500000',
            'days.*.exercises.*.rest_seconds' => 'nullable|integer|between:0,900',
            'days.*.exercises.*.notes' => 'nullable|string|max:500',
            'warnings' => 'nullable|array|max:20', 'warnings.*' => 'string|max:500',
            'unmatched_terms' => 'nullable|array|max:40', 'unmatched_terms.*' => 'string|max:100',
        ]);

        $catalog = $this->catalog($request)->keyBy('id');
        foreach ($data['days'] as $day) {
            foreach ($day['exercises'] as $e) {
                $item = $catalog[$e['exercise_id']] ?? throw AiFailure::invalid('Invalid draft: an exercise is not in your catalog.');
                $need = ['strength' => 'reps', 'time' => 'duration_seconds', 'distance' => 'distance_meters'][$item->tracking_type];
                if (empty($e[$need])) {
                    throw AiFailure::invalid("Invalid draft: {$item->name} needs $need.");
                }
                if (isset($e['load']) && empty($e['load_unit'])) {
                    throw AiFailure::invalid('Invalid draft: a load has no unit.');
                }
                if ($draft) {
                    if (! $this->usable($item->equipment, $context['available'])) {
                        throw AiFailure::invalid("Invalid draft: {$item->name} needs equipment that is not available.");
                    }
                    if (isset($e['load'])) {
                        [$best, $unit] = $this->heaviest($context['history'][$item->id] ?? []);
                        if ($best === null || $unit !== $e['load_unit'] || $e['load'] > $best * 1.1) {
                            throw new AiFailure('unsafe_output', 'output', 'The draft set a load that logged history does not support.');
                        }
                    }
                }
            }
        }

        return $data;
    }

    /** Repair common provider mistakes so a reviewable draft is not discarded for a hold time or a mismatched name. */
    private function normalize(array $output, AiRequest $request): array
    {
        if (isset($output['progression']) && is_string($output['progression'])) {
            $output['progression'] = strtolower($output['progression']);
        }
        $catalog = $this->catalog($request);
        $byId = $catalog->keyBy('id');
        $byName = $catalog->keyBy(fn ($e) => mb_strtolower($e->name));
        foreach (is_array($output['days'] ?? null) ? $output['days'] : [] as $d => $day) {
            foreach (is_array($day['exercises'] ?? null) ? $day['exercises'] : [] as $i => $e) {
                $named = $byName[mb_strtolower(trim((string) ($e['name'] ?? '')))] ?? null;
                $item = $named ?? $byId[$e['exercise_id'] ?? ''] ?? null;
                if ($named) {
                    $e['exercise_id'] = $named->id;
                    $e['name'] = $named->name;
                }
                if ($item?->tracking_type === 'time' && empty($e['duration_seconds'])) {
                    $e['duration_seconds'] = $this->secondsFrom($e['reps'] ?? null) ?? 30;
                }
                if ($item?->tracking_type === 'distance' && empty($e['distance_meters'])) {
                    $meters = $this->metersFrom($e['reps'] ?? null);
                    if ($meters) {
                        $e['distance_meters'] = $meters;
                    }
                }
                if ($item?->tracking_type === 'strength' && empty($e['reps']) && ! empty($e['duration_seconds'])) {
                    $e['reps'] = '8-12';
                }
                if (! empty($e['load']) && empty($e['load_unit'])) {
                    $e['load_unit'] = 'kg';
                }
                if (isset($e['duration_seconds']) && is_numeric($e['duration_seconds'])) {
                    $e['duration_seconds'] = (int) $e['duration_seconds'];
                }
                $output['days'][$d]['exercises'][$i] = $e;
            }
        }

        return $output;
    }

    private function secondsFrom(mixed $reps): ?int
    {
        if (is_int($reps) || is_float($reps)) {
            return max(1, (int) $reps);
        }
        if (! is_string($reps) || ! preg_match('/(\d+)/', $reps, $m)) {
            return null;
        }
        if (preg_match('/\d+\s*-\s*\d+/', $reps)) {
            return null;
        }

        return max(1, (int) $m[1]) * (preg_match('/min/i', $reps) ? 60 : 1);
    }

    private function metersFrom(mixed $reps): ?int
    {
        if (! is_string($reps) || ! preg_match('/(\d+(?:\.\d+)?)\s*(km|m|meters?)?/i', $reps, $m)) {
            return null;
        }
        $value = (float) $m[1];

        return (int) round(str_starts_with(strtolower($m[2] ?? 'm'), 'k') ? $value * 1000 : $value);
    }

    public function publish(AiRequest $request, array $output, array $decision, User $reviewer): ?Model
    {
        $catalog = $this->catalog($request)->keyBy('id');
        $days = collect($output['days'])->sortBy('day_offset')->values()->map(function ($day) use ($catalog) {
            $day['exercises'] = array_map(fn ($e) => array_filter($e, fn ($v) => $v !== null)
                + $catalog[$e['exercise_id']]->only(['name', 'tracking_type', 'instructions', 'media_url', 'equipment']), $day['exercises']);

            return $day;
        })->all();
        $program = Program::create([
            'trainer_id' => $request->trainer_id, 'name' => $output['name'], 'progression' => $output['progression'], 'days' => $days,
            'description' => trim(($output['description'] ?? '')."\n\nAI-assisted draft, reviewed by the trainer."),
        ]);
        Access::audit($reviewer, 'ai.program_published', $program, ['ai_request_id' => $request->id]);

        return $program;
    }

    public function labels(AiRequest $request, array $output): array
    {
        return $this->catalog($request)->pluck('name', 'id')->all();
    }

    protected function exerciseList($catalog): array
    {
        return $catalog->map(fn ($e) => $e->only(['id', 'name', 'category', 'muscle_group', 'equipment', 'tracking_type']))->values()->all();
    }
}
