<?php

namespace App\Domain;

use App\Models\ClientProfile;
use App\Models\FitnessPlanPurchase;
use App\Models\FitnessPlanRun;
use App\Models\PlatformSetting;
use App\Models\Relationship;
use App\Models\SmartAiSubscription;
use App\Models\Workout;

/** The four sources of fitness guidance are additive, not account modes or mutually exclusive subscriptions. */
class FitnessWorkspace
{
    public static function activeWorkouts(ClientProfile $client)
    {
        return Workout::where('client_id', $client->id)->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->where(fn ($self) => $self->whereNull('assignment_id')->whereNull('relationship_id'))
                ->orWhere(fn ($guided) => $guided->whereHas('assignment', fn ($a) => $a->where('status', 'active'))
                    ->whereIn('relationship_id', Relationship::where('client_id', $client->id)->where('status', 'active')->select('id'))));
    }

    public static function eligible($query, string $tomorrow)
    {
        return $query->whereNotIn('status', Coaching::DONE)
            ->where(function ($q) use ($tomorrow) {
                $q->whereNotNull('released_at')->orWhere('status', 'in_progress')
                    ->orWhere(fn ($self) => $self->whereNull('assignment_id')->whereNull('relationship_id')->where('scheduled_date', '<', $tomorrow))
                    ->orWhere(fn ($calendar) => $calendar->where('scheduled_date', '<', $tomorrow)
                        ->whereHas('assignment', fn ($a) => $a->where('progression', 'calendar')))
                    ->orWhere(fn ($sequence) => $sequence->whereHas('assignment', fn ($a) => $a->where('progression', '!=', 'calendar'))
                        ->whereNotExists(fn ($earlier) => $earlier->selectRaw('1')->from('workouts as earlier')
                            ->whereColumn('earlier.assignment_id', 'workouts.assignment_id')
                            ->whereColumn('earlier.sequence_index', '<', 'workouts.sequence_index')
                            ->whereNotIn('earlier.status', Coaching::DONE)));
            });
    }

    /** A bounded, private status response; no notes, plan contents, proof files, or provider calls. */
    public static function summary(ClientProfile $client): array
    {
        $date = now($client->timezone)->toDateString();
        $purchases = FitnessPlanPurchase::where('client_id', $client->id)->whereIn('status', ['owned', 'submitted', 'rejected'])
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'date' => $date,
            'self_managed' => true,
            'plans_owned' => (int) ($purchases['owned'] ?? 0),
            'plans_pending' => (int) ($purchases['submitted'] ?? 0),
            'plans_rejected' => (int) ($purchases['rejected'] ?? 0),
            'active_cycles' => FitnessPlanRun::where('client_id', $client->id)->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->count(),
            'ai_active_until' => SmartAiSubscription::activeUntil($client->id),
            'ai_pending' => SmartAiSubscription::where('client_id', $client->id)->where('status', 'submitted')->exists(),
            'ai_offered' => PlatformSetting::where('key', 'smart_ai.offered')->value('value') === '1',
            ...SmartAiAccess::for($client)->payload(),
        ];
    }
}
