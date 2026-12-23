<?php

namespace App\Domain\Ai\Modules;

use App\Domain\Access;
use App\Domain\Ai\AiFailure;
use App\Models\AiConsent;
use App\Models\AiReminder;
use App\Models\AiRequest;
use App\Models\Appointment;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class PersonalizedReminders extends Module
{
    /** Reminders are never delivered outside these client-local hours. */
    public const QUIET_BEFORE = '07:00';

    public const QUIET_AFTER = '21:00';

    public function rules(): array
    {
        return ['relationship_id' => 'required|string|max:26', 'focus' => 'nullable|string|max:300'];
    }

    public function context(AiRequest $request): array
    {
        $rel = $this->relationship($request, $request->input['relationship_id']);
        if (! AiConsent::has($rel->client_id, 'reminders')) {
            throw new AiFailure('client_ai_consent_missing', 'denied', 'This trainee has not opted in to AI-suggested reminders.');
        }
        $tz = $rel->client->timezone;
        $upcoming = Workout::where('relationship_id', $rel->id)->where('status', 'scheduled')
            ->whereDate('scheduled_date', '>=', now($tz)->toDateString())->whereDate('scheduled_date', '<=', now($tz)->addDays(14)->toDateString())
            ->orderBy('scheduled_date')->get()->map(fn ($w) => ['date' => $w->scheduled_date->toDateString(), 'title' => $this->clean($w->title, $request)])->all();
        $appointments = Appointment::where('relationship_id', $rel->id)->where('status', 'confirmed')->where('starts_at', '>', now())->limit(10)->get()
            ->map(fn ($a) => Carbon::parse($a->starts_at)->setTimezone($tz)->format('Y-m-d H:i'))->all();
        $hours = Workout::where('relationship_id', $rel->id)->whereNotNull('completed_at')->latest('completed_at')->limit(20)->get()
            ->map(fn ($w) => $w->completed_at->copy()->setTimezone($tz)->format('H:00'))->all();
        if (! $upcoming && ! $appointments) {
            throw new AiFailure('nothing_to_analyse', 'denied', 'There are no upcoming workouts or appointments to remind about.');
        }

        return ['data' => [
            'planned_workouts' => $upcoming, 'confirmed_appointments' => $appointments, 'usual_completion_hours' => $hours,
            'allowed_hours' => [self::QUIET_BEFORE, self::QUIET_AFTER], 'focus' => $this->clean($request->input['focus'] ?? null, $request),
        ]];
    }

    public function instructions(): string
    {
        return 'Suggest up to 3 gentle weekly reminders inside allowed_hours, without names or guilt. Return JSON: {"reminders": [{"window_start": "HH:MM", '
            .'"window_end": "HH:MM", "weekdays": [0-6 where 0 is Sunday], "message": string up to 160 characters, "reason": string}]}.';
    }

    public function validate(array $output, array $context, AiRequest $request, bool $draft): array
    {
        $data = $this->check($output, [
            'reminders' => 'required|array|min:1|max:3', 'reminders.*.window_start' => 'required|date_format:H:i',
            'reminders.*.window_end' => 'required|date_format:H:i', 'reminders.*.weekdays' => 'required|array|min:1|max:7',
            'reminders.*.weekdays.*' => 'integer|between:0,6', 'reminders.*.message' => 'required|string|max:160',
            'reminders.*.reason' => 'nullable|string|max:300',
        ]);
        foreach ($data['reminders'] as $r) {
            if ($r['window_start'] < self::QUIET_BEFORE || $r['window_end'] > self::QUIET_AFTER || $r['window_start'] >= $r['window_end']) {
                throw AiFailure::invalid('Invalid draft: reminders must fall between 07:00 and 21:00.');
            }
        }

        return $data;
    }

    /** Approval replaces this client's reminder plan. Delivery is by the ai:send-reminders command. */
    public function publish(AiRequest $request, array $output, array $decision, User $reviewer): ?Model
    {
        $rel = $this->relationship($request, $request->input['relationship_id']);
        AiReminder::where('relationship_id', $rel->id)->update(['active' => false]);
        $last = null;
        foreach ($output['reminders'] as $r) {
            $last = AiReminder::create(['relationship_id' => $rel->id, 'ai_request_id' => $request->id, 'window_start' => $r['window_start'],
                'window_end' => $r['window_end'], 'weekdays' => array_map('intval', $r['weekdays']), 'message' => $r['message']]);
        }
        Access::audit($reviewer, 'ai.reminders_approved', $rel, ['ai_request_id' => $request->id]);

        return $last;
    }
}
