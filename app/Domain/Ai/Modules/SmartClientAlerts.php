<?php

namespace App\Domain\Ai\Modules;

use App\Domain\Access;
use App\Domain\Ai\AiFailure;
use App\Models\AiConsent;
use App\Models\AiRequest;
use App\Models\Appointment;
use App\Models\ClientPackage;
use App\Models\Relationship;
use App\Models\TrainerNote;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Database\Eloquent\Model;

class SmartClientAlerts extends Module
{
    public function rules(): array
    {
        return [];
    }

    private static function ref(Relationship $rel): string
    {
        return 'C'.substr(hash('sha256', $rel->id), 0, 8);
    }

    /** Explainable rules over training, attendance and package data. This list works without any AI. */
    public static function signals(string $trainerId): array
    {
        $out = [];
        foreach (Relationship::with('client.user:id,name')->where('trainer_id', $trainerId)->where('status', 'active')->limit(200)->get() as $rel) {
            $signals = [];
            $workouts = Workout::where('relationship_id', $rel->id);
            $last = (clone $workouts)->max('completed_at');
            if ((clone $workouts)->exists() && (! $last || $last < now()->subDays(14))) {
                $signals['inactive'] = 'No completed workout in 14 days';
            }
            if ($missed = (clone $workouts)->where('status', 'missed')->where('scheduled_date', '>=', now()->subDays(14)->toDateString())->count()) {
                $signals['missed_workouts'] = "$missed missed workout(s) in 14 days";
            }
            if ($pending = (clone $workouts)->whereIn('status', ['completed', 'partial'])->whereNull('trainer_review')->count()) {
                $signals['awaiting_review'] = "$pending completed workout(s) awaiting your review";
            }
            if ($noShows = Appointment::where('relationship_id', $rel->id)->where('status', 'no_show')->where('starts_at', '>=', now()->subDays(30))->count()) {
                $signals['no_show'] = "$noShows no-show(s) in 30 days";
            }
            if (ClientPackage::where('relationship_id', $rel->id)->whereBetween('expires_at', [now(), now()->addDays(14)])->exists()) {
                $signals['package_expiring'] = 'A package expires within 14 days';
            }
            if ($signals) {
                $out[] = ['relationship_id' => $rel->id, 'client_id' => $rel->client_id, 'ref' => self::ref($rel), 'name' => $rel->client->user->name, 'signals' => $signals];
            }
        }

        return $out;
    }

    public function context(AiRequest $request): array
    {
        // Only clients who allowed AI processing are sent; everyone stays on the rules list.
        $rows = array_values(array_filter(self::signals($request->trainer_id), fn ($r) => AiConsent::has($r['client_id'], 'coaching_data')));
        if (! $rows) {
            throw new AiFailure('nothing_to_analyse', 'denied', 'No trainee who allowed AI processing currently needs a follow-up. See the rules list.');
        }

        return ['data' => ['clients' => array_map(fn ($r) => ['client_ref' => $r['ref'], 'signals' => $r['signals']], $rows)],
            'rows' => collect($rows)->keyBy('ref')->all()];
    }

    public function instructions(): string
    {
        return 'Suggest a short, supportive follow-up for the trainer for each trainee, based only on the signals. No medical predictions. Return JSON: '
            .'{"alerts": [{"client_ref": string, "signals": [signal key], "suggestion": string, "priority": "low"|"medium"|"high"}]}.';
    }

    public function validate(array $output, array $context, AiRequest $request, bool $draft): array
    {
        $data = $this->check($output, [
            'alerts' => 'required|array|min:1|max:200', 'alerts.*.client_ref' => 'required|string|distinct', 'alerts.*.signals' => 'present|array|max:6',
            'alerts.*.signals.*' => 'string', 'alerts.*.suggestion' => 'required|string|max:400', 'alerts.*.priority' => 'required|in:low,medium,high',
        ]);
        foreach ($data['alerts'] as $alert) {
            $row = $context['rows'][$alert['client_ref']] ?? throw AiFailure::invalid('Invalid draft: it refers to an unknown trainee. Remove that entry.');
            if ($draft && array_diff($alert['signals'], array_keys($row['signals']))) {
                throw AiFailure::invalid('Invalid draft: it cites a signal that is not recorded.');
            }
        }

        return $data;
    }

    /** Accepted follow-ups become private trainer notes. Nothing is sent to clients. */
    public function publish(AiRequest $request, array $output, array $decision, User $reviewer): ?Model
    {
        $context = $this->context($request);
        $note = null;
        foreach ($output['alerts'] as $alert) {
            $note = TrainerNote::create(['relationship_id' => $context['rows'][$alert['client_ref']]['relationship_id'],
                'body' => 'Follow up: '.$alert['suggestion'], 'shared' => false]);
        }
        Access::audit($reviewer, 'ai.follow_ups_accepted', $request, ['count' => count($output['alerts'])]);

        return $note;
    }

    public function labels(AiRequest $request, array $output): array
    {
        return collect(self::signals($request->trainer_id))->pluck('name', 'ref')->all();
    }
}
