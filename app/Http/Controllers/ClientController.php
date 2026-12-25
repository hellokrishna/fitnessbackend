<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Activity;
use App\Domain\Coaching;
use App\Domain\Discounts;
use App\Domain\Entitlements\FeatureEvaluator;
use App\Domain\FitnessWorkspace;
use App\Domain\Lifecycle;
use App\Domain\Points;
use App\Domain\Refunds;
use App\Domain\WorkoutTiming;
use App\Models\Appointment;
use App\Models\Assignment;
use App\Models\Checkin;
use App\Models\ClientInvoice;
use App\Models\ClientPackage;
use App\Models\ExerciseGuide;
use App\Models\Food;
use App\Models\Goal;
use App\Models\Invitation;
use App\Models\Meal;
use App\Models\Measurement;
use App\Models\Package;
use App\Models\PaymentMethod;
use App\Models\PaymentProof;
use App\Models\PersonalMealPlan;
use App\Models\Relationship;
use App\Models\SetLog;
use App\Models\TrainerNote;
use App\Models\TrainerProfile;
use App\Models\Workout;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ClientController extends Controller
{
    // ---- connection and consent ----

    private function usableInvite(string $token, bool $lock = false): Invitation
    {
        $invite = Invitation::where('token_hash', hash('sha256', $token))->when($lock, fn ($q) => $q->lockForUpdate())->first()
            ?? $this->personalInvite(strtoupper($token));
        abort_unless($invite && ! $invite->revoked_at && $invite->expires_at->isFuture() && ($invite->reusable || $invite->uses === 0),
            404, 'This invitation is invalid, expired or already used.');

        return $invite;
    }

    /** Links use the secret token. The Trainer page accepts by invitation id, and only for the invited email. */
    private function inviteForAccept(string $token, string $email, bool $lock = false): Invitation
    {
        $invite = Invitation::whereKey($token)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($invite) {
            abort_unless($invite->email && $invite->email === $email, 404, 'This invitation is invalid, expired or already used.');
            abort_unless(! $invite->revoked_at && $invite->expires_at->isFuture() && ($invite->reusable || $invite->uses === 0),
                404, 'This invitation is invalid, expired or already used.');

            return $invite;
        }

        return $this->usableInvite($token, $lock);
    }

    /** Never saved: it only carries who is inviting. */
    private function personalInvite(string $code): ?Invitation
    {
        $referrer = null;
        if (! $trainer = TrainerProfile::where('join_code', $code)->first()) {
            $referrer = Relationship::where('referral_code', $code)->where('status', 'active')->first();
        }
        $trainerId = $trainer?->id ?? $referrer?->trainer_id;

        return $trainerId ? (new Invitation)->forceFill([
            'trainer_id' => $trainerId, 'reusable' => true, 'uses' => 0, 'expires_at' => now()->addDay(), 'referred_by' => $referrer?->id,
        ]) : null;
    }

    public function previewInvite(string $token)
    {
        $trainer = TrainerProfile::with('user')->findOrFail($this->usableInvite($token)->trainer_id);
        abort_unless(Access::operational($trainer), 404, 'This trainer is not accepting trainees.');

        return $trainer->only(['display_name', 'bio', 'specialties', 'experience']) + [
            'packages' => GrowthController::packagesOf($trainer),
            'photo_url' => $trainer->user->photo_path ? "/api/v1/invitations/{$token}/photo?v=".$trainer->user->photoVersion() : null,
        ];
    }

    public function previewInvitePhoto(string $token)
    {
        $trainer = TrainerProfile::with('user')->findOrFail($this->usableInvite($token)->trainer_id);
        abort_unless(Access::operational($trainer), 404, 'This trainer is not accepting trainees.');

        return app(ProfilePhotoController::class)->serve($trainer->user);
    }

    /** Invitations emailed to this trainee, so they can accept from the Trainer page without the original link. */
    public function invitations(Request $request)
    {
        $user = $request->user();
        Access::client($user);

        return Invitation::with('trainer.user')->where('email', $user->email)->whereNull('revoked_at')
            ->where('expires_at', '>', now())->where('uses', 0)->latest()->get()
            ->filter(fn (Invitation $invite) => $invite->trainer && Access::operational($invite->trainer))
            ->values()
            ->map(fn (Invitation $invite) => [
                'id' => $invite->id,
                'expires_at' => $invite->expires_at,
                'trainer' => $invite->trainer->only(['id', 'display_name', 'specialties', 'experience', 'bio'])
                    + ['photo_url' => $invite->trainer->user->photoUrl(), 'packages' => GrowthController::packagesOf($invite->trainer)],
            ]);
    }

    public function acceptInvite(Request $request, string $token)
    {
        $client = Access::client($request->user());
        abort_unless($request->user()->hasVerifiedEmail(), 403, 'Verify your email before connecting.');
        $consent = $request->validate(['consent' => 'accepted', 'share_nutrition' => 'boolean', 'share_progress' => 'boolean', 'share_limitations' => 'boolean']);
        unset($consent['consent']);

        return DB::transaction(function () use ($request, $token, $client, $consent) {
            $invite = $this->inviteForAccept($token, $request->user()->email, true);
            abort_if($invite->email && $invite->email !== $request->user()->email, 403, 'This invitation was sent to a different email address.');
            $trainer = TrainerProfile::findOrFail($invite->trainer_id);
            abort_unless(Access::operational($trainer), 409, 'This trainer is not accepting trainees.');

            $rel = Relationship::firstOrNew(['trainer_id' => $trainer->id, 'client_id' => $client->id]);
            if ($rel->status === 'active') {
                return $rel;
            }
            // Only someone new to this trainer counts as a referral.
            if (! $rel->exists && $invite->referred_by) {
                $rel->referred_by = $invite->referred_by;
            }
            $rel->fill($consent + ['status' => 'requested'])->save();
            ConnectionRules::activate($rel);
            if ($invite->exists) {
                $invite->increment('uses');
            }
            Access::audit($request->user(), 'connection.accept_invite', $rel, $consent);
            Access::notify($trainer->user_id, "{$request->user()->name} joined your trainee list", "/trainer/clients/{$rel->id}");

            return $rel;
        });
    }

    public function requestConnection(Request $request)
    {
        $client = Access::client($request->user());
        abort_unless($request->user()->hasVerifiedEmail(), 403, 'Verify your email before connecting.');
        $data = $request->validate(['code' => 'required|string', 'consent' => 'accepted']);
        $trainer = TrainerProfile::find($data['code']);
        abort_unless($trainer && Access::operational($trainer), 404, 'No active trainer matches that code.');
        $rel = Relationship::firstOrNew(['trainer_id' => $trainer->id, 'client_id' => $client->id]);
        if (! in_array($rel->status, ['active', 'requested'])) {
            $rel->fill(['status' => 'requested'])->save();
            Access::notify($trainer->user_id, "{$request->user()->name} asked to connect", '/trainer/clients');
        }

        return $rel;
    }

    public function connections(Request $request)
    {
        $client = Access::client($request->user());

        return Relationship::with(['trainer:id,user_id,display_name,specialties,experience,bio', 'trainer.user'])->where('client_id', $client->id)->latest()->get()
            ->map(function ($rel) {
                $data = $rel->toArray();
                // Photos are visible only while connected or waiting for an answer.
                $data['trainer'] = $rel->trainer->only(['id', 'display_name', 'specialties', 'experience', 'bio'])
                    + ['photo_url' => in_array($rel->status, ['active', 'requested']) ? $rel->trainer->user->photoUrl() : null];

                return $data;
            });
    }

    public function updateConsent(Request $request, string $id)
    {
        $rel = Access::relationship($request->user(), $id, true);
        $data = $request->validate(['share_nutrition' => 'required|boolean', 'share_progress' => 'required|boolean', 'share_limitations' => 'required|boolean']);
        $rel->update($data);
        Access::audit($request->user(), 'consent.updated', $rel, $data);

        return $rel;
    }

    public function disconnect(Request $request, string $id)
    {
        $rel = Access::relationship($request->user(), $id, true);
        DB::transaction(function () use ($request, $rel) {
            $rel->update(['status' => 'ended', 'ended_at' => now()]);
            Workout::where('relationship_id', $rel->id)->whereIn('status', ['scheduled', 'in_progress'])->update(['status' => 'cancelled']);
            Appointment::where('relationship_id', $rel->id)->whereIn('status', ['requested', 'confirmed'])->where('starts_at', '>', now())->update(['status' => 'cancelled']);
            Refunds::voidUnpaid($rel, 'The connection ended before payment.', $request->user());
            Access::audit($request->user(), 'connection.ended', $rel);
        });
        Access::notify($rel->trainer->user_id, "{$request->user()->name} ended the connection", '/trainer/clients');

        return $rel;
    }

    public function saveProfile(Request $request)
    {
        $client = Access::client($request->user());
        $client->fill($request->validate([
            'timezone' => 'required|timezone', 'weight_unit' => 'required|in:kg,lb',
            'preferences' => 'nullable|string|max:2000', 'limitations' => 'nullable|string|max:2000',
            // Optional: sent only by screens that ask for them, so other saves leave them alone.
            'date_of_birth' => 'sometimes|nullable|date_format:Y-m-d|after:1900-01-01|before:today',
            'gender' => 'sometimes|nullable|in:female,male,other',
        ]));
        $changed = $client->isDirty(['preferences', 'limitations', 'date_of_birth', 'gender']);
        $client->save();
        if ($changed) {
            Activity::tell(Relationship::where('client_id', $client->id)->where('status', 'active')->first(), 'profile', 'updated their profile');
        }

        return $client;
    }

    /** Only for what the trainee has chosen to share with the trainer. */
    private function tellTrainer($client, string $consent, string $kind, string $did, string $tab): void
    {
        Activity::tell(Relationship::where('client_id', $client->id)->where('status', 'active')->where($consent, true)->first(), $kind, $did, $tab);
    }

    // ---- today and workouts ----

    public function today(Request $request)
    {
        $client = Access::client($request->user());
        $local = now($client->timezone);
        $today = $local->toDateString();
        $tomorrow = $local->copy()->addDay()->toDateString();
        $workouts = FitnessWorkspace::activeWorkouts($client);
        // Today's sessions and an already-running workout take priority over a backlog or a released future session.
        // Preserve sequential availability even where the next eligible appointment is dated in the future.
        $available = FitnessWorkspace::eligible(clone $workouts, $tomorrow)->with('assignment')
            ->orderByRaw("case when status = 'in_progress' then 0 when scheduled_date = ? then 1 else 2 end", [$today])
            ->orderBy('scheduled_date')->orderBy('sequence_index')->orderBy('id')->limit(12)->get();
        $current = $available->first();
        $next = $current ? null : (clone $workouts)->with('assignment')->where('status', 'scheduled')
            ->where('scheduled_date', '>=', $tomorrow)->orderBy('scheduled_date')->orderBy('sequence_index')->first();
        $relIds = Relationship::where('client_id', $client->id)->select('id');
        $recorded = Measurement::where('client_id', $client->id)->distinct()->pluck('metric')
            ->map(fn ($metric) => Measurement::canonicalMetric($metric))->all();
        $hasGoal = Goal::where('client_id', $client->id)->exists();

        return [
            'date' => $today,
            'workout' => $current,
            'available_workouts' => $available,
            'fitness_workspace' => FitnessWorkspace::summary($client),
            'completed_today' => Workout::where('client_id', $client->id)->whereIn('status', ['completed', 'partial'])->where('completed_at', '>=', $local->copy()->startOfDay()->utc())->where('completed_at', '<', $local->copy()->addDay()->startOfDay()->utc())->count(),
            'next' => $next,
            'has_program' => $current !== null || $next !== null || $workouts->exists(),
            'appointment' => Appointment::whereIn('relationship_id', $relIds)->whereIn('status', ['requested', 'confirmed'])
                ->where('ends_at', '>=', now())->orderBy('starts_at')->first(),
            'meal_plan' => Assignment::whereIn('relationship_id', Relationship::where('client_id', $client->id)->where('status', 'active')->select('id'))
                ->where('status', 'active')->latest()->get()->flatMap(fn ($a) => collect($a->meals)->where('date', $today)->flatMap(fn ($m) => $m['items']))->values(),
            'personal_meal_plan' => PersonalMealPlan::where('client_id', $client->id)->whereDate('planned_on', $today)->get(),
            'meals_today' => Meal::where('client_id', $client->id)->where('eaten_on', '>=', $today)->where('eaten_on', '<', $tomorrow)->oldest()->get(),
            'needs_setup' => $recorded === [] && ! $hasGoal,
            'missing' => $this->missingDetails($client, $recorded, $hasGoal),
            'notes' => TrainerNote::whereIn('relationship_id', $relIds)->where('shared', true)->latest()->limit(3)->get(),
        ];
    }

    public function workouts(Request $request)
    {
        $client = Access::client($request->user());
        $filters = $request->validate(['period' => 'nullable|in:available,today,upcoming,history,all', 'origin' => 'nullable|in:personal,ready,ai,trainer', 'page' => 'nullable|integer|min:1']);
        $today = now($client->timezone)->toDateString();
        $period = $filters['period'] ?? 'all';
        $mine = Workout::where('client_id', $client->id);
        // Historical records remain visible, even after a trainer connection ends.
        if (in_array($period, ['available', 'today', 'upcoming'], true)) {
            $mine = FitnessWorkspace::activeWorkouts($client);
        }
        match ($period) {
            'available' => FitnessWorkspace::eligible($mine, now($client->timezone)->addDay()->toDateString()),
            'today' => $mine->whereDate('scheduled_date', $today),
            'upcoming' => $mine->where('scheduled_date', '>', $today)->whereNotIn('status', Coaching::DONE),
            'history' => $mine->where(fn ($q) => $q->where('scheduled_date', '<', $today)->orWhereIn('status', Coaching::DONE)),
            default => null,
        };
        match ($filters['origin'] ?? null) {
            'trainer' => $mine->whereNotNull('relationship_id'),
            'ready' => $mine->whereNotNull('fitness_plan_run_id'),
            'ai' => $mine->where('source', 'ai'),
            'personal' => $mine->whereNull('relationship_id')->whereNull('assignment_id')->whereNull('fitness_plan_run_id')->where('source', '!=', 'ai'),
            default => null,
        };
        // Preserve the old unfiltered initial page for existing clients of this endpoint.
        $page = $filters['page'] ?? ($request->hasAny(['period', 'origin']) ? 1 : intdiv((clone $mine)->where('scheduled_date', '>', $today)->count(), 40) + 1);
        if ($period === 'available') {
            $mine->orderByRaw("case when status = 'in_progress' then 0 when scheduled_date = ? then 1 else 2 end", [$today]);
        }
        return $mine->orderBy('scheduled_date', in_array($period, ['available', 'today', 'upcoming'], true) ? 'asc' : 'desc')
            ->orderBy('sequence_index')->orderBy('id')->paginate(40, ['*'], 'page', $page);
    }
    private function ownWorkout(Request $request, string $id): Workout
    {
        return Workout::where('client_id', Access::client($request->user())->id)->findOrFail($id);
    }

    public function workout(Request $request, string $id)
    {
        $workout = $this->ownWorkout($request, $id);
        $ids = collect($workout->exercises)->pluck('exercise_id');
        $previous = [];
        foreach (Workout::with('logs')->where('client_id', $workout->client_id)->whereKeyNot($id)->whereIn('status', ['completed', 'partial'])
            ->orderByDesc('completed_at')->limit(30)->get() as $past) {
            foreach ($past->exercises as $i => $e) {
                if ($ids->contains($e['exercise_id']) && ! isset($previous[$e['exercise_id']])) {
                    $previous[$e['exercise_id']] = $past->logs->where('exercise_index', $i)->sortBy('set_index')->values();
                }
            }
        }

        // Looked up live, so a video the trainer adds later also appears on workouts already published.
        $trainerId = Relationship::whereKey($workout->relationship_id)->where('status', 'active')->value('trainer_id');
        $guides = $trainerId ? ExerciseGuide::where('trainer_id', $trainerId)->whereIn('exercise_id', $ids)->get()->keyBy('exercise_id') : collect();
        // Videos and coaching advice come with a paid package.
        $locked = $guides->isNotEmpty() && ! ClientPackage::paidFor($workout->client_id, $trainerId);

        return $workout->load('logs')->toArray() + [
            'guides' => (object) ($locked ? [] : $guides->toArray()),
            'guides_locked' => $locked,
            'available' => Coaching::isAvailable($workout, $request->user()->client->timezone),
            'previous' => (object) $previous,
            'server_now' => now()->toIso8601String(),
        ];
    }

    public function logSet(Request $request, string $id, int $exercise, int $set)
    {
        $workout = $this->ownWorkout($request, $id);
        $rel = $workout->relationship_id ? Access::relationship($request->user(), $workout->relationship_id, true) : null;

        $started = $workout->started_at;
        $saved = $this->recordSet($request, $workout, $rel, $exercise, $set);
        // A first set that was skipped already has its own alert.
        if ($rel && ! $started && $saved->status === 'completed') {
            Lifecycle::once("workout:{$workout->id}:started", $rel->trainer->user_id,
                Str::limit("{$request->user()->name} started a workout: {$workout->title}", 250),
                "/trainer/clients/{$rel->id}/log?workout={$workout->id}", email: false);
        }

        return $saved;
    }

    /** Shared by the trainee and their trainer; the caller has already checked access to the workout. */
    public function recordSet(Request $request, Workout $workout, ?Relationship $rel, int $exercise, int $set)
    {
        $spec = $workout->exercises[$exercise] ?? null;
        abort_unless($spec && $set >= 0 && $set < $spec['sets'], 404);
        abort_unless(Coaching::isAvailable($workout, $rel?->client->timezone ?? Access::client($request->user())->timezone), 409, 'This workout is not open for logging.');

        $need = fn (string $type) => $spec['tracking_type'] === $type ? 'required_if:status,completed' : 'nullable';
        $data = $request->validate([
            'status' => 'required|in:completed,skipped', 'client_request_id' => 'required|string|max:64', 'expected_version' => 'nullable|integer',
            'reps' => [$need('strength'), 'nullable', 'integer', 'between:0,1000'],
            'load' => 'nullable|numeric|between:0,1000', 'load_unit' => 'required_with:load|nullable|in:kg,lb',
            'duration_seconds' => [$need('time'), 'nullable', 'integer', 'between:0,86400'],
            'distance_meters' => [$need('distance'), 'nullable', 'integer', 'between:0,500000'],
            'performed_at' => 'nullable|date',
        ]);
        $expected = $data['expected_version'] ?? null;
        unset($data['expected_version']);
        // The device's clock is kept for sets logged offline, but never a time in the future.
        $data['performed_at'] = min(now(), isset($data['performed_at']) ? Carbon::parse($data['performed_at'])->setTimezone(config('app.timezone')) : now());

        $saved = DB::transaction(function () use ($workout, $exercise, $set, $data, $expected, $request, $rel) {
            $locked = Workout::lockForUpdate()->findOrFail($workout->id);
            abort_unless(Coaching::isAvailable($locked, $rel?->client->timezone ?? Access::client($request->user())->timezone) && $locked->exercises === $workout->exercises, 409, 'Workout changed. Reload before logging.');
            $workout = $locked;
            $key = ['workout_id' => $workout->id, 'exercise_index' => $exercise, 'set_index' => $set];
            $log = SetLog::where($key)->lockForUpdate()->first();
            if ($log && $log->client_request_id === $data['client_request_id']) {
                return $log; // retried request
            }
            abort_if($log && $expected !== $log->version, 409, 'This set was changed elsewhere. Reload before saving.');
            abort_if($workout->paused_at, 409, 'Resume the workout before logging a set.');
            $workout->update(['status' => 'in_progress', 'started_at' => $workout->started_at ?? $data['performed_at']]);
            if (! $log) {
                if ($data['status'] === 'completed') {
                    $target = (int) ($workout->exercises[$exercise]['rest_seconds'] ?? 0);
                    // Never award rest after the final planned set.
                    $planned = array_sum(array_column($workout->exercises, 'sets'));
                    if ($workout->logs()->count() + 1 >= $planned) {
                        $target = 0;
                    }
                    WorkoutTiming::afterSet($workout, $target, $data['performed_at']);
                    $workout->save();
                }

                return SetLog::create($key + $data);
            }
            unset($data['performed_at']); // a correction keeps the original time
            $log->update($data + ['version' => $log->version + 1]);

            return $log;
        });

        // The trainer hears about the first skipped set straight away, once per workout.
        if ($rel && $data['status'] === 'skipped' && $request->user()->role === 'client') {
            Lifecycle::once("workout:{$workout->id}:set-skipped", $rel->trainer->user_id,
                Str::limit("{$request->user()->name} skipped a set in: {$workout->title}", 250),
                "/trainer/clients/{$rel->id}/log?workout={$workout->id}");
        }

        return $saved;
    }

    public function finishWorkout(Request $request, string $id)
    {
        $workout = $this->ownWorkout($request, $id);
        $rel = $workout->relationship_id ? Access::relationship($request->user(), $workout->relationship_id, true) : null;

        return $this->closeWorkout($request, $workout, $rel);
    }

    public function closeWorkout(Request $request, Workout $workout, ?Relationship $rel)
    {
        $data = $request->validate(['action' => 'required|in:complete,skip', 'note' => 'required_if:action,skip|nullable|string|max:1000', 'energy_mode' => 'nullable|in:bodyweight,resistance,mixed_gym,reported', 'reported_kcal' => 'required_if:energy_mode,reported|nullable|integer|between:0,3000']);

        return DB::transaction(function () use ($request, $workout, $rel, $data) {
            $workout = Workout::lockForUpdate()->findOrFail($workout->id);
            if (in_array($workout->status, ['completed', 'partial', 'skipped'])) {
                return $workout;
            }
            abort_unless(Coaching::isAvailable($workout, $rel?->client->timezone ?? Access::client($request->user())->timezone), 409, 'This workout is not open.');
            $byTrainer = $request->user()->role === 'trainer';

            $planned = array_sum(array_column($workout->exercises, 'sets'));
            $done = $workout->logs()->where('status', 'completed')->count();
            abort_if($data['action'] === 'complete' && $done === 0, 422, 'Log at least one set before finishing.');
            $status = $data['action'] === 'skip' ? 'skipped' : ($done >= $planned ? 'completed' : 'partial');
            // Freeze session timing; energy is optional and never a calorie target.
            WorkoutTiming::finish($workout, $status === 'skipped' ? null : ($data['energy_mode'] ?? null), isset($data['reported_kcal']) ? (int) $data['reported_kcal'] : null);
            // The note belongs to the trainee, so a trainer finishing the workout leaves it alone.
            $workout->update(['status' => $status, 'completed_at' => $status === 'skipped' ? null : now()]
                + ($byTrainer ? [] : ['client_note' => $data['note'] ?? null]));
            $did = ['skipped' => 'skipped a workout', 'partial' => 'skipped part of a workout', 'completed' => 'completed a workout'][$status];
            if ($byTrainer) {
                Access::audit($request->user(), 'workout.finished_by_trainer', $workout);
                Access::notify($rel->client->user_id, Str::limit("Your trainer logged your workout: {$workout->title}", 250), "/client/workouts/{$workout->id}");
            } elseif ($rel) {
                Access::notify($rel->trainer->user_id, Str::limit("{$request->user()->name} $did: {$workout->title}", 250),
                    "/trainer/clients/{$rel->id}/log?workout={$workout->id}");
            }
            $earned = $rel && $status === 'completed' ? Points::workoutDone($rel, $workout->id) : 0;

            return $workout->toArray() + ['points_earned' => $earned];
        });
    }

    // ---- food, goals, measurements, check-ins ----

    public function foods(Request $request)
    {
        $request->validate(['q' => 'nullable|string|max:100', 'category' => 'nullable|string|max:80', 'limit' => 'nullable|integer|min:1|max:200']);
        $q = $request->string('q')->toString();
        $category = $request->string('category')->toString();

        return Food::where(fn ($w) => $w->whereNull('owner_user_id')->orWhere('owner_user_id', $request->user()->id))->where('status', 'published')
            ->when($q !== '', fn ($query) => $query->where('name', 'like', "%$q%"))
            ->when($category !== '', fn ($query) => $query->where('category', $category))->orderBy('name')->limit($request->integer('limit', 30))->get();
    }

    public function addFood(Request $request)
    {
        Access::client($request->user());

        return Food::create($request->validate(CatalogRules::food()) + ['owner_user_id' => $request->user()->id, 'source' => 'Entered by trainee']);
    }

    public function meals(Request $request)
    {
        $data = $request->validate(['date' => 'nullable|date_format:Y-m-d']);
        $query = Meal::where('client_id', Access::client($request->user())->id)->orderByDesc('eaten_on')->latest();
        return isset($data['date']) ? $query->whereDate('eaten_on', $data['date'])->get() : $query->limit(60)->get();
    }

    public function addMeal(Request $request)
    {
        $client = Access::client($request->user());
        $data = $request->validate([
            'eaten_on' => 'required|date|before_or_equal:tomorrow', 'meal_type' => 'required|in:breakfast,lunch,dinner,snack,other',
            'notes' => 'nullable|string|max:500', 'items' => 'required|array|min:1|max:30',
            // An item is either a food from the list, or a quick entry of a name and its calories.
            'items.*.food_id' => 'nullable|string', 'items.*.servings' => 'required_with:items.*.food_id|numeric|between:0.1,50',
            'items.*.name' => 'required_without:items.*.food_id|string|max:120', 'items.*.kcal' => 'required_without:items.*.food_id|numeric|between:0,5000',
        ]);
        $data['items'] = array_map(function ($item) use ($request) {
            if (empty($item['food_id'])) {
                return ['food_id' => null, 'name' => $item['name'], 'serving_label' => 'portion', 'servings' => 1.0, 'kcal' => (float) $item['kcal'],
                    'protein_g' => null, 'carbs_g' => null, 'fat_g' => null, 'source' => 'Entered by trainee'];
            }
            $food = Food::where(fn ($w) => $w->whereNull('owner_user_id')->orWhere('owner_user_id', $request->user()->id))->findOrFail($item['food_id']);
            $scale = fn ($v) => $v === null ? null : round($v * $item['servings'], 1);

            // Snapshot, so later catalog edits do not change history.
            return ['food_id' => $food->id, 'name' => $food->name, 'serving_label' => $food->serving_label, 'servings' => (float) $item['servings'],
                'kcal' => $scale($food->kcal), 'protein_g' => $scale($food->protein_g), 'carbs_g' => $scale($food->carbs_g),
                'fat_g' => $scale($food->fat_g), 'source' => $food->source];
        }, $data['items']);

        $meal = Meal::create($data + ['client_id' => $client->id]);
        $this->tellTrainer($client, 'share_nutrition', 'meal', 'logged their food', 'Nutrition');

        return $meal;
    }

    public function deleteMeal(Request $request, string $id)
    {
        Meal::where('client_id', Access::client($request->user())->id)->findOrFail($id)->delete();

        return response()->noContent();
    }

    public function progress(Request $request)
    {
        $client = Access::client($request->user());
        $goals = Goal::where('client_id', $client->id)->latest()->get();
        $counts = Workout::where('client_id', $client->id)->whereIn('status', ['completed', 'partial', 'skipped', 'missed'])
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $from = now($client->timezone)->subDays(29)->startOfDay()->utc();
        $recent = Workout::where('client_id', $client->id)->whereIn('status', ['completed', 'partial'])->where('completed_at', '>=', $from)->where('completed_at', '<=', now());
        $sessionStats = (clone $recent)->selectRaw("count(*) as sessions, count(session_seconds) as timed_sessions, coalesce(sum(session_seconds),0) as seconds, coalesce(sum(rest_seconds_total),0) as rest_seconds, coalesce(sum(case when energy_source = 'reported' then energy_kcal else 0 end),0) as reported_kcal, coalesce(sum(case when energy_source like 'estimated_%' then energy_kcal else 0 end),0) as estimated_kcal")->first();
        // MariaDB treats LOAD as a reserved word, so the weight column must be quoted in raw SQL.
        $load = DB::connection()->getQueryGrammar()->wrap('load');
        $setStats = SetLog::whereIn('workout_id', (clone $recent)->select('id'))->where('status', 'completed')
            ->selectRaw("count(*) as sets, coalesce(sum(reps),0) as reps, coalesce(sum(case when load_unit = 'lb' then {$load} * reps * 0.45359237 when load_unit = 'kg' then {$load} * reps else 0 end),0) as volume_kg")->first();

        return [
            'session_stats' => ['sessions' => (int) $sessionStats->sessions, 'timed_sessions' => (int) $sessionStats->timed_sessions,
                'seconds' => (int) $sessionStats->seconds, 'rest_seconds' => (int) $sessionStats->rest_seconds,
                'reported_kcal' => (int) $sessionStats->reported_kcal, 'estimated_kcal' => (int) $sessionStats->estimated_kcal,
                'sets' => (int) $setStats->sets, 'reps' => (int) $setStats->reps, 'volume_kg' => round((float) $setStats->volume_kg, 1)],
            'missing' => $this->missingDetails($client, hasGoal: $goals->isNotEmpty()),
            'goals' => $goals,
            'measurements' => Measurement::where('client_id', $client->id)->orderByDesc('measured_on')->orderByDesc('id')->limit(200)->get()
                ->each(fn ($m) => $m->metric = Measurement::canonicalMetric($m->metric)),
            'workouts_completed' => (int) $counts->get('completed', 0),
            'workouts_eligible' => (int) $counts->sum(),
        ];
    }

    /** What was skipped at sign-up and is still empty. Gender and limitations are left out: not answering is an answer. */
    private function missingDetails($client, ?array $recorded = null, ?bool $hasGoal = null): array
    {
        $recorded ??= Measurement::where('client_id', $client->id)->distinct()->pluck('metric')->all();
        $recorded = array_map(fn ($metric) => Measurement::canonicalMetric($metric), $recorded);
        $hasGoal ??= Goal::where('client_id', $client->id)->exists();

        return array_values(array_filter([
            $client->date_of_birth ? null : 'date of birth',
            $client->preferences ? null : 'experience and equipment',
            $hasGoal ? null : 'a goal',
            ...array_map(fn ($m) => in_array($m, $recorded, true) ? null : strtolower($m),
                ['Body weight', 'Height', 'Waist', 'Hip', 'Chest', 'Arm', 'Thigh']),
        ]));
    }

    public function addMeasurement(Request $request)
    {
        $client = Access::client($request->user());

        $data = $request->validate([
            'metric' => 'required|string|max:40', 'value' => 'required|numeric|between:0,100000', 'unit' => 'required|string|max:10',
            'measured_on' => 'required|date|before_or_equal:tomorrow',
        ]);
        $data['metric'] = Measurement::canonicalMetric($data['metric']);
        $measurement = Measurement::create($data + ['client_id' => $client->id]);
        $this->tellTrainer($client, 'share_progress', 'measurement', 'updated their measurements', 'Progress');

        return $measurement;
    }

    public function saveGoal(Request $request, ?string $id = null)
    {
        $client = Access::client($request->user());
        $data = $request->validate([
            'title' => 'required|string|max:150', 'notes' => 'nullable|string|max:1000', 'target_date' => 'nullable|date',
            'status' => 'in:active,achieved,paused,closed',
        ]);
        if ($id) {
            return tap(Goal::where('client_id', $client->id)->findOrFail($id))->update($data);
        }

        $goal = Goal::create($data + ['client_id' => $client->id]);
        $this->tellTrainer($client, 'share_progress', 'goal', 'added a new goal', 'Progress');

        return $goal;
    }

    public function checkin(Request $request, FeatureEvaluator $features)
    {
        $client = Access::client($request->user());
        $rel = Relationship::where('client_id', $client->id)->where('status', 'active')->firstOrFail();
        $features->require($rel->trainer, 'client.checkins');
        $data = $request->validate([
            'energy' => 'nullable|integer|between:1,5', 'soreness' => 'nullable|integer|between:1,5', 'sleep' => 'nullable|integer|between:1,5',
            'pain_flag' => 'boolean', 'notes' => 'nullable|string|max:1000',
        ]);
        $checkin = Checkin::updateOrCreate(['relationship_id' => $rel->id, 'checked_on' => now($client->timezone)->toDateString().' 00:00:00'], $data);
        if ($checkin->pain_flag) {
            Access::notify($rel->trainer->user_id, "{$request->user()->name} reported pain in a check-in", "/trainer/clients/{$rel->id}");
        } else {
            Activity::tell($rel, 'checkin', 'sent a check-in');
        }

        return $checkin;
    }

    // ---- packages and direct trainer payments ----

    public function billing(Request $request)
    {
        $client = Access::client($request->user());
        $rels = Relationship::where('client_id', $client->id)->get();
        $active = $rels->firstWhere('status', 'active');
        $balance = $active ? Points::balance($active->id) : 0;
        $rules = Points::rules();

        return [
            'points' => $active && ($active->trainer->rewards_on || $balance > 0) ? [
                'rewards_on' => (bool) $active->trainer->rewards_on, 'points_workout' => $rules['workout'],
                'points_referral' => $rules['referral'], 'points_purchase' => $rules['purchase'],
                'balance' => $balance, 'value_minor' => $rules['value_minor'],
                'max_percent' => $rules['max_percent'], 'history' => Points::history($active->id),
            ] : null,
            'packages' => $active ? Package::where('trainer_id', $active->trainer_id)->where('is_active', true)->orderBy('price_minor')->get()
                ->map(fn ($p) => $p->toArray() + ['discount_minor' => Discounts::for($active, $p)['discount_minor']]) : [],
            'methods' => $active ? PaymentMethod::where('trainer_id', $active->trainer_id)->where('is_active', true)->get() : [],
            'invoices' => ClientInvoice::with(['proofs', 'payments'])->whereIn('relationship_id', $rels->pluck('id'))->latest()->get(),
            'owned' => ClientPackage::whereIn('relationship_id', $rels->pluck('id'))->latest()->get()
                ->map(fn ($p) => $p->toArray() + ['remaining' => (int) $p->ledger()->sum('delta')]),
        ];
    }

    public function choosePackage(Request $request, string $id)
    {
        $client = Access::client($request->user());
        $rel = Relationship::where('client_id', $client->id)->where('status', 'active')->firstOrFail();
        abort_unless(Access::operational($rel->trainer), 409, 'Your trainer cannot sell new packages right now.');
        $package = Package::where('trainer_id', $rel->trainer_id)->where('is_active', true)->findOrFail($id);
        $data = $request->validate(['promo_code' => 'nullable|string|max:20', 'use_points' => 'boolean']);
        $code = $data['promo_code'] ?? null;
        $usePoints = (bool) ($data['use_points'] ?? false);

        return DB::transaction(function () use ($rel, $package, $code, $usePoints) {
            Relationship::whereKey($rel->id)->lockForUpdate()->first(); // one discount cannot be taken twice
            $open = ClientInvoice::where('relationship_id', $rel->id)->where('status', 'issued')->where('terms->package_id', $package->id)->lockForUpdate()->first();
            if ($open && ! $code && (! $usePoints || isset($open->terms['points_used']))) {
                return $open;
            }
            abort_if($open && PaymentProof::where('invoice_id', $open->id)->exists(), 409, 'You already sent a payment for this package, so its price is fixed.');
            // Repricing keeps the promo code and points the open invoice already had.
            $usePoints = $usePoints || isset($open?->terms['points_used']);
            $price = Discounts::for($rel, $package, $code ?? ($open?->terms['promo_code'] ?? null), $open?->id);
            if ($open) {
                Points::release($rel->id, $open->id);
            }
            // Points come off after the promo or referral discount.
            $points = $usePoints ? Points::usable(Points::balance($rel->id), $price['amount_minor']) : 0;
            if ($points) {
                $off = Points::worth($points);
                $price['amount_minor'] -= $off;
                $price['terms'] = ['points_used' => $points, 'points_off_minor' => $off] + $price['terms'];
            }
            $values = [
                'amount_minor' => $price['amount_minor'],
                'terms' => ['package_id' => $package->id] + $package->only(['name', 'session_count', 'validity_days', 'price_minor', 'ai_food', 'program_id', 'meal_template_id']) + $price['terms'],
            ];
            $invoice = $open
                ? tap($open)->update($values)
                : ClientInvoice::create($values + ['relationship_id' => $rel->id, 'number' => Access::number('INV'), 'currency' => $package->currency]);
            if ($points) {
                Points::hold($rel->id, $invoice->id, $points);
            }

            return $invoice;
        });
    }

    /** An unpaid invoice the client no longer wants; points and promo code uses on it are freed. */
    public function cancelInvoice(Request $request, string $id)
    {
        $client = Access::client($request->user());
        $invoice = ClientInvoice::whereHas('relationship', fn ($q) => $q->where('client_id', $client->id))->findOrFail($id);

        return DB::transaction(function () use ($request, $invoice) {
            $invoice = ClientInvoice::lockForUpdate()->findOrFail($invoice->id);
            abort_if(PaymentProof::where('invoice_id', $invoice->id)->where('status', 'submitted')->exists(), 409, 'You already sent a payment, so this invoice cannot be cancelled.');

            return Refunds::void($invoice, 'Cancelled by the trainee', $request->user());
        });
    }

    public function submitProof(Request $request, string $id)
    {
        $client = Access::client($request->user());
        $invoice = ClientInvoice::whereHas('relationship', fn ($q) => $q->where('client_id', $client->id)->where('status', 'active'))->findOrFail($id);
        $data = $request->validate([
            'amount_minor' => 'required|integer|min:1|max:'.($invoice->amount_minor - $invoice->paid_minor),
            'reference' => 'nullable|string|max:100', 'paid_on' => 'required|date|before_or_equal:tomorrow',
            'proof' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
        ]);
        unset($data['proof']);
        $proof = DB::transaction(function () use ($request, $invoice, $data) {
            // Locked, so a void or a second upload cannot slip in between the checks and the insert.
            $invoice = ClientInvoice::lockForUpdate()->findOrFail($invoice->id);
            abort_unless(in_array($invoice->status, ['issued', 'partially_paid']), 409, 'This invoice is not open for payment.');
            abort_if(PaymentProof::where('invoice_id', $invoice->id)->where('status', 'submitted')->exists(), 409, 'A proof is already awaiting review.');

            return PaymentProof::create($data + ['invoice_id' => $invoice->id, 'proof_path' => $request->file('proof')->store('proofs/client', 'local')]);
        });
        Access::notify($invoice->relationship->trainer->user_id, "Payment proof from {$request->user()->name}", '/trainer/payments');

        return $proof;
    }
}
