<?php

namespace App\Domain;

use App\Domain\Entitlements\FeatureEvaluator;
use App\Models\AvailabilityException;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/** Shared gates for the coaching modules. Scope always starts from the signed-in user. */
class CoachingScope
{
    /** The signed-in client's active trainer connection, if any. */
    public static function activeRelationship(User $user): ?Relationship
    {
        return Relationship::where('client_id', Access::client($user)->id)->where('status', 'active')->first();
    }

    /** The client's active connection with the feature switched on, else 403. */
    public static function clientFeature(User $user, string $key): Relationship
    {
        $rel = self::activeRelationship($user);
        abort_unless($rel, 403, 'Connect with a trainer to use this feature.');
        app(FeatureEvaluator::class)->require($rel->trainer, $key);

        return $rel;
    }

    /** One of this trainer's active clients (404 otherwise), optionally with a feature switched on. */
    public static function trainerClient(User $user, string $relationshipId, ?string $feature = null): Relationship
    {
        abort_unless($user->role === 'trainer', 403);
        $rel = Access::relationship($user, $relationshipId, true);
        if ($feature) {
            app(FeatureEvaluator::class)->require($rel->trainer, $feature);
        }

        return $rel;
    }

    public static function enabled(TrainerProfile $trainer, string $key): bool
    {
        return app(FeatureEvaluator::class)->decide($trainer, $key)['enabled'];
    }

    /** True when any part of the session falls on a leave day in the trainer's timezone. */
    public static function onLeave(TrainerProfile $trainer, Carbon $start, Carbon $end): bool
    {
        $from = $start->copy()->setTimezone($trainer->timezone)->toDateString();
        $to = $end->copy()->subSecond()->setTimezone($trainer->timezone)->toDateString();

        return AvailabilityException::where('trainer_id', $trainer->id)->whereDate('starts_on', '<=', $to)->whereDate('ends_on', '>=', $from)->exists();
    }

    /** Private files are only ever streamed from an already authorised action. */
    public static function file(string $path, ?string $name = null)
    {
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, $name, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
