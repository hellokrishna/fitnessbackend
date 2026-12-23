<?php

namespace App\Domain\Ai\Modules;

use App\Domain\Access;
use App\Domain\Ai\AiFailure;
use App\Models\AiRequest;
use App\Models\Appointment;
use App\Models\Goal;
use App\Models\Meal;
use App\Models\Measurement;
use App\Models\Relationship;
use App\Models\TrainerNote;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** Narrative over one client's records in a period. Numbers are always computed here, not by the provider. */
abstract class RecordsModule extends Module
{
    public function rules(): array
    {
        return [
            'relationship_id' => 'required|string|max:26', 'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from|before_or_equal:tomorrow',
        ];
    }

    /** Deterministic metrics, also the fallback report when AI is off. */
    public static function metrics(Relationship $rel, string $from, string $to): array
    {
        $workouts = Workout::with('logs')->where('relationship_id', $rel->id)->whereDate('scheduled_date', '>=', $from)
            ->whereDate('scheduled_date', '<=', $to)->orderBy('scheduled_date')->limit(120)->get();
        $appointments = Appointment::where('relationship_id', $rel->id)->whereBetween('starts_at', [$from.' 00:00:00', $to.' 23:59:59'])->get();
        $records = $workouts->map(fn ($w) => [
            'ref' => 'W'.substr(hash('sha256', $w->id), 0, 8), 'date' => $w->scheduled_date->toDateString(), 'title' => $w->title, 'status' => $w->status,
            'planned_sets' => array_sum(array_column($w->exercises, 'sets')), 'completed_sets' => $w->logs->where('status', 'completed')->count(),
        ])->values();
        $measurements = $rel->share_progress ? Measurement::where('client_id', $rel->client_id)->whereDate('measured_on', '>=', $from)
            ->whereDate('measured_on', '<=', $to)->orderBy('measured_on')->limit(100)->get() : collect();
        $measurementRecords = $measurements->map(fn ($m) => [
            'ref' => 'M'.substr(hash('sha256', $m->id), 0, 8), 'date' => Carbon::parse($m->measured_on)->toDateString(),
            'metric' => $m->metric, 'value' => (float) $m->value, 'unit' => $m->unit,
        ])->values();
        $meals = $rel->share_nutrition ? Meal::where('client_id', $rel->client_id)->whereDate('eaten_on', '>=', $from)->whereDate('eaten_on', '<=', $to)->get() : null;

        return [
            'metrics' => [
                'period' => "$from to $to",
                'workouts_scheduled' => $workouts->whereNotIn('status', ['cancelled'])->count(),
                'workouts_completed' => $workouts->where('status', 'completed')->count(),
                'workouts_partial' => $workouts->where('status', 'partial')->count(),
                'workouts_missed' => $workouts->where('status', 'missed')->count(),
                'sessions_attended' => $appointments->where('status', 'completed')->count(),
                'sessions_no_show' => $appointments->where('status', 'no_show')->count(),
                'meals_logged' => $meals?->count(), // null = not shared
            ],
            'workouts' => $records->all(),
            'measurements' => $measurementRecords->all(),
        ];
    }

    public function context(AiRequest $request): array
    {
        $in = $request->input;
        $rel = $this->relationship($request, $in['relationship_id']);
        $data = self::metrics($rel, $in['from'], $in['to']);
        if (! $data['workouts'] && ! $data['measurements'] && ! $data['metrics']['sessions_attended']) {
            throw new AiFailure('nothing_to_analyse');
        }
        foreach ($data['workouts'] as &$w) {
            $w['title'] = $this->clean($w['title'], $request);
        }
        unset($w);
        $data['goals'] = $rel->share_progress
            ? Goal::where('client_id', $rel->client_id)->where('status', 'active')->limit(10)->get()->map(fn ($g) => $this->clean($g->title, $request))->all()
            : [];

        return ['data' => $data, 'refs' => array_merge(array_column($data['workouts'], 'ref'), array_column($data['measurements'], 'ref'))];
    }

    protected function refsRule(array $output, array $context, string $list): void
    {
        foreach ($output[$list] ?? [] as $item) {
            foreach ($item['refs'] ?? [] as $ref) {
                if (! in_array($ref, $context['refs'], true)) {
                    throw AiFailure::invalid('Invalid draft: it cites a record that does not exist.');
                }
            }
        }
    }

    public function labels(AiRequest $request, array $output): array
    {
        $rel = Relationship::find($request->relationship_id ?? $request->input['relationship_id']);
        if (! $rel || $rel->status !== 'active') {
            return [];
        }
        $data = self::metrics($rel, $request->input['from'], $request->input['to']);

        return collect($data['workouts'])->mapWithKeys(fn ($w) => [$w['ref'] => "{$w['date']} {$w['title']} ({$w['status']})"])
            ->merge(collect($data['measurements'])->mapWithKeys(fn ($m) => [$m['ref'] => "{$m['date']} {$m['metric']} {$m['value']} {$m['unit']}"]))->all();
    }

    /** Approval saves a note on the client record; it reaches the client only if the trainer chooses to share. */
    protected function note(AiRequest $request, string $body, array $decision, User $reviewer): Model
    {
        $rel = $this->relationship($request, $request->input['relationship_id']);
        $share = (bool) ($decision['share'] ?? false);
        $note = TrainerNote::create(['relationship_id' => $rel->id, 'body' => mb_substr($body, 0, 6000), 'shared' => $share]);
        if ($share) {
            Access::notify($rel->client->user_id, 'Your trainer shared a progress note', '/client/today');
        }
        Access::audit($reviewer, 'ai.note_published', $note, ['ai_request_id' => $request->id, 'shared' => $share]);

        return $note;
    }
}
