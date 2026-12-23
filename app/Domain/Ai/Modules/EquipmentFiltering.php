<?php

namespace App\Domain\Ai\Modules;

use App\Domain\Access;
use App\Domain\Ai\AiFailure;
use App\Models\AiRequest;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class EquipmentFiltering extends Module
{
    public function rules(): array
    {
        return ['program_id' => 'required|string|max:26', 'equipment' => 'required|string|max:300'];
    }

    /** Deterministic matching, also the fallback when AI is off: same tracking type, available equipment. */
    public function match(AiRequest $request): array
    {
        $program = $this->program($request, $request->input['program_id']);
        $available = $this->equipmentList($request->input['equipment']);
        $catalog = $this->catalog($request);
        $blocked = [];
        foreach (collect($program->days)->pluck('exercises')->flatten(1)->unique('exercise_id') as $e) {
            if ($this->usable($e['equipment'] ?? null, $available)) {
                continue;
            }
            $muscle = $catalog->firstWhere('id', $e['exercise_id'])?->muscle_group;
            $candidates = $catalog->filter(fn ($c) => $c->tracking_type === $e['tracking_type'] && $this->usable($c->equipment, $available))
                ->sortByDesc(fn ($c) => $c->muscle_group === $muscle)->take(12);
            $blocked[] = [
                'exercise_id' => $e['exercise_id'], 'name' => $e['name'], 'muscle_group' => $muscle, 'equipment' => $e['equipment'],
                'candidates' => $candidates->map(fn ($c) => $c->only(['id', 'name', 'muscle_group', 'equipment']))->values()->all(),
            ];
        }

        return $blocked;
    }

    public function context(AiRequest $request): array
    {
        $blocked = array_values(array_filter($this->match($request), fn ($b) => $b['candidates']));
        if (! $blocked) {
            throw new AiFailure('nothing_to_analyse', 'denied', 'No exercise in this program needs a replacement that the catalog can provide.');
        }
        $data = $blocked;
        foreach ($data as &$row) {
            $row['name'] = $this->clean($row['name'], $request);
        }
        unset($row);

        return ['data' => ['available_equipment' => $this->equipmentList($request->input['equipment']), 'unavailable_exercises' => $data],
            'allowed' => collect($blocked)->mapWithKeys(fn ($b) => [$b['exercise_id'] => array_column($b['candidates'], 'id')])->all()];
    }

    public function instructions(): string
    {
        return 'For each unavailable exercise pick the closest alternative from its own candidates list. Return JSON: '
            .'{"replacements": [{"exercise_id": string, "alternative_id": string, "reason": string}]}.';
    }

    public function validate(array $output, array $context, AiRequest $request, bool $draft): array
    {
        $data = $this->check($output, [
            'replacements' => 'required|array|min:1|max:30', 'replacements.*.exercise_id' => 'required|string|distinct',
            'replacements.*.alternative_id' => 'required|string', 'replacements.*.reason' => 'required|string|max:300',
        ]);
        foreach ($data['replacements'] as $r) {
            if (! in_array($r['alternative_id'], $context['allowed'][$r['exercise_id']] ?? [], true)) {
                throw AiFailure::invalid('Invalid draft: an alternative does not match the catalog or the available equipment.');
            }
        }

        return $data;
    }

    public function publish(AiRequest $request, array $output, array $decision, User $reviewer): ?Model
    {
        $source = $this->program($request, $request->input['program_id']);
        $catalog = $this->catalog($request)->keyBy('id');
        $swaps = collect($output['replacements'])->keyBy('exercise_id');
        $days = $source->days;
        foreach ($days as &$day) {
            foreach ($day['exercises'] as &$e) {
                if ($swap = $swaps->get($e['exercise_id'])) {
                    $item = $catalog[$swap['alternative_id']];
                    unset($e['load'], $e['load_unit']); // a load does not carry across movements
                    $e = array_merge($e, ['exercise_id' => $item->id], $item->only(['name', 'tracking_type', 'instructions', 'media_url', 'equipment']));
                }
            }
            unset($e);
        }
        unset($day);
        $program = Program::create([
            'trainer_id' => $request->trainer_id, 'name' => mb_substr($source->name, 0, 100).' (equipment swap)', 'progression' => $source->progression,
            'days' => $days, 'description' => trim($source->description."\n\nExercises swapped from AI suggestions reviewed by the trainer."),
        ]);
        Access::audit($reviewer, 'ai.program_published', $program, ['ai_request_id' => $request->id, 'source_program_id' => $source->id]);

        return $program;
    }

    public function labels(AiRequest $request, array $output): array
    {
        return $this->catalog($request)->pluck('name', 'id')->all();
    }
}
