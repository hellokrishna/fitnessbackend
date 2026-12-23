<?php

namespace App\Domain\Ai\Modules;

use App\Domain\Access;
use App\Domain\Ai\AiFailure;
use App\Domain\Coaching;
use App\Models\AiRequest;
use App\Models\Appointment;
use App\Models\AvailabilityRule;
use App\Models\Relationship;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class SmartRescheduling extends Module
{
    public function rules(): array
    {
        return ['workout_id' => 'required|string|max:26', 'constraints' => 'nullable|string|max:500'];
    }

    private function workout(AiRequest $request): Workout
    {
        $workout = Workout::whereIn('relationship_id', Relationship::where('trainer_id', $request->trainer_id)->select('id'))->find($request->input['workout_id']);
        if (! $workout || ! in_array($workout->status, ['scheduled', 'missed'], true)) {
            throw new AiFailure('record_unavailable');
        }

        return $workout;
    }

    public function context(AiRequest $request): array
    {
        $workout = $this->workout($request);
        $rel = $this->relationship($request, $workout->relationship_id);
        $today = now($request->trainer->timezone)->startOfDay();
        $others = Workout::where('assignment_id', $workout->assignment_id)->whereKeyNot($workout->id)->whereNotIn('status', ['cancelled'])
            ->orderBy('sequence_index')->get();
        $open = $others->whereNotIn('status', Coaching::DONE);
        $taken = $open->map(fn ($w) => $w->scheduled_date->toDateString())->values()->all();
        // Program order is preserved: the session stays between its unfinished neighbours.
        $after = $open->where('sequence_index', '<', $workout->sequence_index)->max(fn ($w) => $w->scheduled_date->toDateString());
        $before = $open->where('sequence_index', '>', $workout->sequence_index)->min(fn ($w) => $w->scheduled_date->toDateString());
        $weekdays = AvailabilityRule::where('trainer_id', $request->trainer_id)->pluck('weekday')->unique()->values()->all();
        $candidates = [];
        for ($i = 0; $i < 28; $i++) {
            $date = $today->copy()->addDays($i);
            $d = $date->toDateString();
            if (! in_array($d, $taken) && (! $after || $d > $after) && (! $before || $d < $before) && (! $weekdays || in_array($date->dayOfWeek, $weekdays))) {
                $candidates[] = $d;
            }
        }
        if (! $candidates) {
            throw new AiFailure('nothing_to_analyse', 'denied', 'No date keeps the program order; reschedule manually.');
        }

        return ['data' => [
            'workout' => ['title' => $this->clean($workout->title, $request), 'originally' => $workout->scheduled_date->toDateString(), 'status' => $workout->status],
            'candidate_dates' => $candidates,
            'other_sessions' => $others->map(fn ($w) => ['date' => $w->scheduled_date->toDateString(), 'status' => $w->status])->values()->all(),
            'booked_appointment_dates' => Appointment::where('relationship_id', $rel->id)->where('status', 'confirmed')->where('starts_at', '>', now())
                ->get()->map(fn ($a) => Carbon::parse($a->starts_at)->toDateString())->all(),
            'constraints' => $this->clean($request->input['constraints'] ?? null, $request),
        ], 'candidates' => $candidates];
    }

    public function instructions(): string
    {
        return 'Propose up to 3 new dates for the workout, chosen only from candidate_dates, allowing for recovery between sessions. '
            .'Return JSON: {"options": [{"date": "YYYY-MM-DD", "reason": string, "impact": string}]}.';
    }

    public function validate(array $output, array $context, AiRequest $request, bool $draft): array
    {
        $data = $this->check($output, [
            'options' => 'required|array|min:1|max:3', 'options.*.date' => 'required|date_format:Y-m-d|distinct',
            'options.*.reason' => 'required|string|max:300', 'options.*.impact' => 'nullable|string|max:300',
        ]);
        foreach ($data['options'] as $option) {
            if (! in_array($option['date'], $context['candidates'], true)) {
                throw AiFailure::invalid('Invalid draft: a proposed date is not possible.');
            }
        }

        return $data;
    }

    public function publish(AiRequest $request, array $output, array $decision, User $reviewer): ?Model
    {
        $workout = $this->workout($request);
        $choice = $output['options'][(int) ($decision['choice'] ?? 0)] ?? abort(422, 'Choose one of the proposed dates.');
        $workout->update(['scheduled_date' => $choice['date'], 'status' => 'scheduled']);
        Access::audit($reviewer, 'ai.workout_rescheduled', $workout, ['ai_request_id' => $request->id, 'date' => $choice['date']]);
        Access::notify(Relationship::find($workout->relationship_id)->client->user_id, "Your trainer moved {$workout->title}", "/client/workouts/{$workout->id}");

        return $workout;
    }
}
