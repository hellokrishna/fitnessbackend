<?php

namespace App\Domain\Ai\Modules;

use App\Domain\Ai\AiFailure;
use App\Domain\Coaching;
use App\Models\AiRequest;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class TemplateRecommendations extends Module
{
    public function rules(): array
    {
        return ['goal' => 'required|string|max:500', 'equipment' => 'nullable|string|max:300', 'relationship_id' => 'nullable|string|max:26'];
    }

    public function context(AiRequest $request): array
    {
        $in = $request->input;
        $limitations = null;
        if (! empty($in['relationship_id'])) {
            $rel = $this->relationship($request, $in['relationship_id']);
            $limitations = $rel->share_limitations ? $this->clean($rel->client->limitations, $request) : null;
        }
        $programs = Program::where('trainer_id', $request->trainer_id)->latest()->limit(30)->get();
        if ($programs->isEmpty()) {
            throw new AiFailure('nothing_to_analyse', 'denied', 'Create at least one program first.');
        }

        return ['data' => [
            'goal' => $this->clean($in['goal'], $request), 'available_equipment' => $this->equipmentList($in['equipment'] ?? null),
            'client_stated_limitations' => $limitations,
            'templates' => $programs->map(fn ($p) => [
                'program_id' => $p->id, 'name' => $this->clean($p->name, $request), 'description' => $this->clean($p->description, $request),
                'days' => count($p->days),
                'exercises' => collect($p->days)->pluck('exercises')->flatten(1)->map(fn ($e) => $this->clean($e['name'], $request).' ('.($e['equipment'] ?? 'none').')')->unique()->values()->all(),
            ])->all(),
        ], 'ids' => $programs->pluck('id')->all()];
    }

    public function instructions(): string
    {
        return 'Rank up to 5 of the trainer\'s templates for the goal and equipment. Return JSON: '
            .'{"recommendations": [{"program_id": string, "explanation": string, "gaps": string|null}]} in best-first order.';
    }

    public function validate(array $output, array $context, AiRequest $request, bool $draft): array
    {
        $data = $this->check($output, [
            'recommendations' => 'required|array|min:1|max:5', 'recommendations.*.program_id' => 'required|string|distinct',
            'recommendations.*.explanation' => 'required|string|max:500', 'recommendations.*.gaps' => 'nullable|string|max:300',
        ]);
        foreach ($data['recommendations'] as $r) {
            if (! in_array($r['program_id'], $context['ids'], true)) {
                throw AiFailure::invalid('Invalid draft: it recommends a template you do not have.');
            }
        }

        return $data;
    }

    /** The first remaining recommendation is the selection; it is assigned only when the trainer gives a start date. */
    public function publish(AiRequest $request, array $output, array $decision, User $reviewer): ?Model
    {
        $program = $this->program($request, $output['recommendations'][0]['program_id']);
        if (empty($decision['start_date'])) {
            return $program;
        }
        abort_if(empty($request->input['relationship_id']), 422, 'Choose a trainee in the request to assign a template.');
        $start = Carbon::parse($decision['start_date']);
        abort_if($start->lt(now()->subDay()->startOfDay()), 422, 'The start date is in the past.');

        return Coaching::assign($program, $this->relationship($request, $request->input['relationship_id']), $start);
    }

    public function labels(AiRequest $request, array $output): array
    {
        return Program::where('trainer_id', $request->trainer_id)->pluck('name', 'id')->all();
    }
}
