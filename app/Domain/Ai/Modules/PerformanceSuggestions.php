<?php

namespace App\Domain\Ai\Modules;

use App\Domain\Access;
use App\Domain\Ai\AiFailure;
use App\Models\AiRequest;
use App\Models\Checkin;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Candidate progression changes. Nothing changes until the trainer approves, and then only in a new program copy. */
class PerformanceSuggestions extends Module
{
    public function rules(): array
    {
        return [
            'relationship_id' => 'required|string|max:26', 'program_id' => 'required|string|max:26',
            'max_increase_pct' => 'required|numeric|between:0,10',
        ];
    }

    public function context(AiRequest $request): array
    {
        $rel = $this->relationship($request, $request->input['relationship_id']);
        $program = $this->program($request, $request->input['program_id']);
        $history = $this->history($rel);
        $exercises = collect($program->days)->pluck('exercises')->flatten(1)->filter(fn ($e) => isset($history[$e['exercise_id']]))
            ->unique('exercise_id')->values()->map(fn ($e) => [
                'exercise_id' => $e['exercise_id'], 'name' => $this->clean($e['name'], $request), 'tracking_type' => $e['tracking_type'],
                'target' => array_filter(array_intersect_key($e, array_flip(['sets', 'reps', 'load', 'load_unit', 'duration_seconds', 'distance_meters']))),
                'sessions_newest_first' => $history[$e['exercise_id']],
            ])->all();
        if (! $exercises) {
            throw new AiFailure('nothing_to_analyse', 'denied', 'No logged sets match the exercises in this program.');
        }
        $pain = Checkin::where('relationship_id', $rel->id)->where('pain_flag', true)->whereDate('checked_on', '>=', now()->subDays(14))->exists();

        return ['data' => ['max_increase_pct' => (float) $request->input['max_increase_pct'], 'recent_pain_reported' => $pain, 'exercises' => $exercises],
            'history' => $history, 'ids' => array_column($exercises, 'exercise_id'), 'pain' => $pain];
    }

    public function instructions(): string
    {
        return 'Suggest cautious progression changes from the comparable logged sessions. Never increase load by more than max_increase_pct, '
            .'and never increase anything when recent_pain_reported is true. Return JSON: {"suggestions": [{"exercise_id": string, '
            .'"action": "increase"|"hold"|"decrease", "load": number|null, "load_unit": "kg"|"lb"|null, "reps": string|null, '
            .'"rationale": string, "flags": [string]}]}.';
    }

    public function validate(array $output, array $context, AiRequest $request, bool $draft): array
    {
        foreach (is_array($output['suggestions'] ?? null) ? $output['suggestions'] : [] as $i => $s) {
            if (is_int($s['reps'] ?? null)) {
                $output['suggestions'][$i]['reps'] = (string) $s['reps'];
            }
        }
        $data = $this->check($output, [
            'suggestions' => 'required|array|min:1|max:30', 'suggestions.*.exercise_id' => 'required|string|distinct',
            'suggestions.*.action' => 'required|in:increase,hold,decrease', 'suggestions.*.load' => 'nullable|numeric|between:0,1000',
            'suggestions.*.load_unit' => 'nullable|in:kg,lb', 'suggestions.*.reps' => 'nullable|string|max:20',
            'suggestions.*.rationale' => 'required|string|max:400', 'suggestions.*.flags' => 'nullable|array|max:5',
            'suggestions.*.flags.*' => 'string|max:100',
        ]);
        foreach ($data['suggestions'] as $s) {
            if (! in_array($s['exercise_id'], $context['ids'], true)) {
                throw AiFailure::invalid('Invalid draft: a suggestion refers to an exercise without comparable history.');
            }
            if (isset($s['load']) && empty($s['load_unit'])) {
                throw AiFailure::invalid('Invalid draft: a load has no unit.');
            }
            if (! $draft) {
                continue; // the trainer's own edits are their professional decision
            }
            if ($context['pain'] && $s['action'] === 'increase') {
                throw new AiFailure('unsafe_output', 'output', 'The draft increased training despite a recent pain report.');
            }
            [$best, $unit] = $this->heaviest($context['history'][$s['exercise_id']]);
            if (isset($s['load']) && ($best === null || $unit !== $s['load_unit']
                || $s['load'] > $best * (1 + $request->input['max_increase_pct'] / 100) + 0.001 || $s['load'] < $best * 0.5)) {
                throw new AiFailure('unsafe_output', 'output', 'A suggested load is outside the allowed range.');
            }
            $reps = collect($context['history'][$s['exercise_id']][0]['sets'])->max('reps');
            if (isset($s['reps']) && $reps && (int) $s['reps'] > $reps + 3) {
                throw new AiFailure('unsafe_output', 'output', 'A suggested repetition jump is too large.');
            }
        }

        return $data;
    }

    public function publish(AiRequest $request, array $output, array $decision, User $reviewer): ?Model
    {
        $source = $this->program($request, $request->input['program_id']);
        $changes = collect($output['suggestions'])->keyBy('exercise_id');
        $days = $source->days;
        foreach ($days as &$day) {
            foreach ($day['exercises'] as &$e) {
                if ($s = $changes->get($e['exercise_id'])) {
                    $e = array_merge($e, array_filter(array_intersect_key($s, array_flip(['load', 'load_unit', 'reps'])), fn ($v) => $v !== null));
                }
            }
            unset($e);
        }
        unset($day);
        $program = Program::create([
            'trainer_id' => $request->trainer_id, 'name' => mb_substr($source->name, 0, 100).' (progression)', 'progression' => $source->progression,
            'days' => $days, 'description' => trim($source->description."\n\nTargets adjusted from AI suggestions reviewed by the trainer."),
        ]);
        Access::audit($reviewer, 'ai.program_published', $program, ['ai_request_id' => $request->id, 'source_program_id' => $source->id]);

        return $program;
    }

    public function labels(AiRequest $request, array $output): array
    {
        return collect(Program::find($request->input['program_id'])?->days)->pluck('exercises')->flatten(1)->pluck('name', 'exercise_id')->all();
    }
}
