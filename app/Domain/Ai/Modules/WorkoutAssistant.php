<?php

namespace App\Domain\Ai\Modules;

use App\Models\AiRequest;

class WorkoutAssistant extends ProgramDraft
{
    public function rules(): array
    {
        return [
            'goal' => 'required|string|max:500', 'experience' => 'required|in:beginner,intermediate,advanced',
            'days_per_week' => 'required|integer|between:1,7', 'equipment' => 'nullable|string|max:300',
            'relationship_id' => 'nullable|string|max:26', 'notes' => 'nullable|string|max:1000',
        ];
    }

    public function context(AiRequest $request): array
    {
        $in = $request->input;
        $available = $this->equipmentList($in['equipment'] ?? null);
        $catalog = $this->catalog($request)->filter(fn ($e) => $this->usable($e->equipment, $available));
        $data = [
            'goal' => $this->clean($in['goal'], $request), 'experience' => $in['experience'], 'days_per_week' => (int) $in['days_per_week'],
            'trainer_notes' => $this->clean($in['notes'] ?? null, $request),
        ];
        $history = [];
        if (! empty($in['relationship_id'])) {
            $rel = $this->relationship($request, $in['relationship_id']);
            $history = $this->history($rel, 2);
            $data['history'] = $history;
            $data['client_stated_limitations'] = $rel->share_limitations ? $this->clean($rel->client->limitations, $request) : null;
        }
        $data['catalog'] = $this->exerciseList($catalog);

        return ['data' => $data, 'available' => $available, 'history' => $history];
    }

    public function instructions(): string
    {
        return 'Draft a one-week training program for the trainer to review. Respect the goal, experience, days and stated limitations. '.self::SCHEMA;
    }
}
