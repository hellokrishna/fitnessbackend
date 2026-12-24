<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Account\ProofAlert;
use App\Domain\Coaching;
use App\Domain\Entitlements\FeatureEvaluator;
use App\Domain\Points;
use App\Domain\StarterTemplates;
use App\Http\Controllers\Coaching\GuidanceController;
use App\Models\Appointment;
use App\Models\Assignment;
use App\Models\AvailabilityRule;
use App\Models\Checkin;
use App\Models\ClientInvoice;
use App\Models\ClientPackage;
use App\Models\CommissionEntry;
use App\Models\Exercise;
use App\Models\Goal;
use App\Models\Invitation;
use App\Models\Machine;
use App\Models\Meal;
use App\Models\MealTemplate;
use App\Models\MealTemplateAssignment;
use App\Models\Measurement;
use App\Models\Package;
use App\Models\PaymentMethod;
use App\Models\PaymentProof;
use App\Models\PlatformInvoice;
use App\Models\PlatformPlan;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\TrainerNote;
use App\Models\TrainerSubscription;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TrainerController extends Controller
{
    // ---- onboarding and Nexis billing (allowed before the account is operational) ----

    public function saveProfile(Request $request)
    {
        $trainer = Access::trainer($request->user(), false);
        $trainer->update($request->validate([
            'display_name' => 'required|string|max:100', 'bio' => 'nullable|string|max:2000', 'specialties' => 'nullable|string|max:255',
            'experience' => 'nullable|string|max:255', 'timezone' => 'required|timezone', 'listed' => 'sometimes|boolean',
        ]));

        return $trainer;
    }

    public function submit(Request $request)
    {
        $trainer = Access::trainer($request->user(), false);
        abort_unless($request->user()->hasVerifiedEmail(), 403, 'Verify your email before submitting.');
        abort_unless(in_array($trainer->review_state, ['draft', 'rejected']), 409, 'Already submitted.');
        abort_unless($trainer->bio && $trainer->specialties, 422, 'Add a biography and specialties first.');
        $trainer->update(['review_state' => 'submitted', 'review_note' => null]);
        Access::audit($request->user(), 'trainer.submitted', $trainer);
        Access::notifyAdmins("{$trainer->display_name} sent a trainer profile for review", "/admin/trainers/{$trainer->id}");

        return $trainer;
    }

    public function billing(Request $request)
    {
        $trainer = Access::trainer($request->user(), false);

        return [
            'state' => Access::commercialState($trainer),
            // The onboarding fee is charged once: only until a first Nexis payment has been confirmed.
            'onboarding_due' => ! PlatformInvoice::where('trainer_id', $trainer->id)->where('status', 'paid')->exists(),
            'plans' => PlatformPlan::where('is_active', true)->orderBy('price_minor')->get(),
            'subscriptions' => TrainerSubscription::where('trainer_id', $trainer->id)->latest()->get(),
            'invoices' => PlatformInvoice::where('trainer_id', $trainer->id)->latest()->get(),
            'commission' => CommissionEntry::where('trainer_id', $trainer->id)->latest()->limit(100)->get(),
        ];
    }

    public function subscribe(Request $request)
    {
        $trainer = Access::trainer($request->user(), false);
        $data = $request->validate(['plan_id' => 'required|string', 'accept_terms' => 'accepted']);
        $plan = PlatformPlan::where('is_active', true)->findOrFail($data['plan_id']);

        return DB::transaction(function () use ($trainer, $plan) {
            $trainer->newQuery()->lockForUpdate()->find($trainer->id);
            if ($open = PlatformInvoice::where('trainer_id', $trainer->id)->whereIn('status', ['issued', 'submitted'])->lockForUpdate()->first()) {
                abort_if($open->status === 'submitted', 409, 'A payment is already awaiting review.');
                $open->update(['status' => 'void']);
                Points::release($trainer->id, $open->id);
                TrainerSubscription::whereKey($open->subscription_id)->update(['state' => 'cancelled']);
            }
            $firstTime = ! PlatformInvoice::where('trainer_id', $trainer->id)->where('status', 'paid')->exists();
            $amount = $plan->price_minor + ($firstTime ? $plan->onboarding_fee_minor : 0);
            $sub = TrainerSubscription::create([
                'trainer_id' => $trainer->id, 'plan_id' => $plan->id,
                'terms' => $plan->only(['name', 'billing_interval', 'currency', 'price_minor', 'onboarding_fee_minor', 'commission_bps', 'client_limit', 'grace_days']),
            ]);

            return PlatformInvoice::create([
                'trainer_id' => $trainer->id, 'subscription_id' => $sub->id, 'number' => Access::number('NX'),
                'currency' => $plan->currency, 'amount_minor' => $amount,
            ]);
        });
    }

    public function platformProofFile(Request $request, string $id)
    {
        $trainer = Access::trainer($request->user(), false);
        $invoice = PlatformInvoice::where('trainer_id', $trainer->id)->whereNotNull('proof_path')->findOrFail($id);

        return Storage::disk('local')->response($invoice->proof_path);
    }

    public function platformProof(Request $request, string $id)
    {
        $trainer = Access::trainer($request->user(), false);
        PlatformInvoice::where('trainer_id', $trainer->id)->findOrFail($id);
        $data = $request->validate(['reference' => 'nullable|string|max:100', 'proof' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:5120']);

        $invoice = DB::transaction(function () use ($request, $trainer, $id, $data) {
            // Locked, so a plan change cannot void the invoice while the proof is being attached.
            $invoice = PlatformInvoice::where('trainer_id', $trainer->id)->lockForUpdate()->findOrFail($id);
            abort_unless($invoice->status === 'issued', 409, 'This invoice is not awaiting payment.');
            $invoice->update(['reference' => $data['reference'] ?? null, 'status' => 'submitted', 'proof_path' => $request->file('proof')->store('proofs/platform', 'local')]);

            return $invoice;
        });
        ProofAlert::send($request->user(), "Plan invoice {$invoice->number}", '/admin/invoices', $invoice->amount_minor, $invoice->currency, $invoice->reference, $invoice->proof_path);

        return $invoice;
    }

    // ---- operating workspace ----

    public function dashboard(Request $request)
    {
        $t = Access::trainer($request->user());
        $rels = Relationship::where('trainer_id', $t->id);
        $active = (clone $rels)->where('status', 'active')->select('id');
        $counts = $rels->whereIn('status', ['active', 'requested'])->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $local = now($t->timezone);

        return [
            'active_clients' => (int) $counts->get('active', 0),
            'requests' => (int) $counts->get('requested', 0),
            'upcoming' => Appointment::with('relationship.client.user:id,name,photo_path')->where('trainer_id', $t->id)
                ->whereIn('status', ['requested', 'confirmed'])->where('ends_at', '>=', now())->orderBy('starts_at')->limit(5)->get()
                ->map(function ($appointment) {
                    $row = $appointment->toArray();
                    $row['relationship']['client']['user']['photo_url'] = $appointment->relationship->client->user->photoUrl();

                    return $row;
                }),
            'todays_workouts' => Workout::whereIn('relationship_id', $active)->where('scheduled_date', '>=', $local->toDateString())
                ->where('scheduled_date', '<', $local->copy()->addDay()->toDateString())->count(),
            'missed_workouts' => Workout::whereIn('relationship_id', $active)->where('status', 'missed')->where('scheduled_date', '>=', now()->subDays(7))->count(),
            'awaiting_review' => Workout::whereIn('relationship_id', $active)->whereIn('status', ['completed', 'partial'])->whereNull('trainer_review')->count(),
            'pending_payments' => PaymentProof::where('status', 'submitted')->whereHas('invoice', fn ($q) => $q->whereIn('relationship_id', $active))->count(),
        ];
    }

    public function clients(Request $request)
    {
        $t = Access::trainer($request->user());
        $request->validate(['status' => 'nullable|string|max:20', 'q' => 'nullable|string|max:100']);
        $status = $request->string('status', 'active')->toString();
        $q = $request->string('q')->toString();

        return Relationship::with('client.user:id,name,email,photo_path')->where('trainer_id', $t->id)->where('status', $status)
            ->when($q !== '', fn ($query) => $query->whereHas('client.user', fn ($u) => $u->where('name', 'like', "%$q%")))
            ->when($status === 'active', fn ($query) => $query->withMax('workouts as last_workout_at', 'completed_at'))
            ->latest()->paginate(min(500, max(1, $request->integer('per_page', 25))))->through(fn ($r) => [
                'id' => $r->id, 'status' => $r->status, 'name' => $r->client->user->name, 'email' => $r->client->user->email,
                // Photos are visible while the request is open or the connection is active.
                'photo_url' => in_array($r->status, ['active', 'requested'], true) ? $r->client->user->photoUrl() : null,
                'started_at' => $r->started_at,
                // Last activity = most recent completed workout.
                'last_workout_at' => $r->status === 'active' ? $r->last_workout_at : null,
            ]);
    }

    public function client(Request $request, string $id)
    {
        $rel = Access::relationship($request->user(), $id, true);
        $client = $rel->client->load('user:id,name,email,photo_path');
        $packages = ClientPackage::where('relationship_id', $rel->id)->withSum('ledger as remaining', 'delta')->latest()->get()
            ->map(fn ($p) => array_replace($p->toArray(), ['remaining' => (int) $p->remaining]));

        return [
            'relationship' => $rel->only(['id', 'status', 'share_nutrition', 'share_progress', 'share_limitations', 'started_at']),
            'name' => $client->user->name, 'email' => $client->user->email, 'photo_url' => $client->user->photoUrl(),
            // Body details follow the same consent as progress.
            'age' => $rel->share_progress && $client->date_of_birth ? Carbon::parse($client->date_of_birth)->age : null,
            'gender' => $rel->share_progress ? $client->gender : null,
            'sessions' => Appointment::where('relationship_id', $rel->id)->whereIn('status', ['requested', 'confirmed'])
                ->where('ends_at', '>=', now())->orderBy('starts_at')->limit(5)->get(),
            'meal_guidance' => MealTemplateAssignment::where('relationship_id', $rel->id)->where('status', 'active')->latest()->get(),
            'preferences' => $client->preferences,
            'limitations' => $rel->share_limitations ? $client->limitations : null,
            'workouts' => Workout::with('logs')->where('relationship_id', $rel->id)->orderByDesc('scheduled_date')->limit(40)->get(),
            'meals' => $rel->share_nutrition ? Meal::where('client_id', $client->id)->orderByDesc('eaten_on')->limit(30)->get() : null,
            'measurements' => $rel->share_progress ? Measurement::where('client_id', $client->id)->orderByDesc('measured_on')->limit(60)->get() : null,
            'goals' => $rel->share_progress ? Goal::where('client_id', $client->id)->latest()->get() : null,
            'checkins' => Checkin::where('relationship_id', $rel->id)->orderByDesc('checked_on')->limit(14)->get(),
            'notes' => TrainerNote::where('relationship_id', $rel->id)->latest()->get(),
            'packages' => $packages,
        ];
    }

    public function addNote(Request $request, string $id)
    {
        $rel = Access::relationship($request->user(), $id, true);
        $data = $request->validate(['body' => 'required|string|max:3000', 'shared' => 'boolean']);

        return TrainerNote::create($data + ['relationship_id' => $rel->id]);
    }

    public function decideRequest(Request $request, string $id)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate(['decision' => 'required|in:accept,decline']);
        $rel = DB::transaction(function () use ($t, $id, $data) {
            $rel = Relationship::where('trainer_id', $t->id)->where('status', 'requested')->lockForUpdate()->findOrFail($id);
            if ($data['decision'] === 'accept') {
                ConnectionRules::activate($rel);
            } else {
                $rel->update(['status' => 'declined']);
            }

            return $rel;
        });
        Access::audit($request->user(), "connection.{$data['decision']}", $rel);
        Access::notify($rel->client->user_id, "Your connection request was {$data['decision']}ed", '/client/connection');

        return $rel;
    }

    public function invitations(Request $request)
    {
        return Invitation::where('trainer_id', Access::trainer($request->user())->id)->latest()->limit(50)->get()
            ->map(fn (Invitation $invite) => $invite->toArray() + ['status' => $invite->status()]);
    }

    public function invite(Request $request)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate(['email' => 'nullable|email', 'reusable' => 'boolean']);
        $token = Str::random(48); // only the digest is stored
        $email = isset($data['email']) ? Str::lower($data['email']) : null;
        $invite = Invitation::create([
            'trainer_id' => $t->id, 'token_hash' => hash('sha256', $token), 'email' => $email,
            'reusable' => empty($email) && ($data['reusable'] ?? false), 'expires_at' => now()->addDays(config('nexis.invite_ttl_days')),
        ]);
        if ($email && $invitee = User::where('email', $email)->where('role', 'client')->first()) {
            Access::notify($invitee->id, "{$t->display_name} invited you to train", '/client/connection');
        }

        return ['invitation' => $invite->toArray() + ['status' => $invite->status()], 'url' => config('nexis.frontend_url')."/invite/$token", 'code' => $t->id];
    }

    public function revokeInvite(Request $request, string $id)
    {
        Invitation::where('trainer_id', Access::trainer($request->user())->id)->findOrFail($id)->update(['revoked_at' => now()]);

        return response()->noContent();
    }

    // ---- catalog and programs ----

    public function exercises(Request $request)
    {
        $t = Access::trainer($request->user());
        $request->validate(['q' => 'nullable|string|max:100']);
        $q = $request->string('q')->toString();

        return Exercise::where(fn ($w) => $w->whereNull('trainer_id')->orWhere('trainer_id', $t->id))->where('status', 'published')
            ->when($q !== '', fn ($query) => $query->where('name', 'like', "%$q%"))->orderBy('name')->limit(1000)->get();
    }

    public function saveExercise(Request $request)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate(CatalogRules::exercise() + ['machine_id' => 'nullable|string']);
        $machineId = $data['machine_id'] ?? null;
        unset($data['machine_id']);
        $exercise = Exercise::create($data + ['trainer_id' => $t->id]);
        if ($machineId) {
            $machine = Machine::where('status', 'published')
                ->where(fn ($q) => $q->whereNull('trainer_id')->orWhere('trainer_id', $t->id))
                ->findOrFail($machineId);
            $machine->exercises()->syncWithoutDetaching([$exercise->id]);
            if (! $exercise->equipment) {
                $exercise->update(['equipment' => $machine->name]);
            }
        }

        return $exercise->fresh();
    }

    public function programs(Request $request)
    {
        return Program::where('trainer_id', Access::trainer($request->user())->id)->latest()->get();
    }

    public function saveProgram(Request $request, ?string $id = null)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate([
            'name' => 'required|string|max:120', 'description' => 'nullable|string|max:2000', 'progression' => 'required|in:calendar,sequential',
            'days' => 'required|array|min:1|max:93',
            'days.*.title' => 'required|string|max:100', 'days.*.day_offset' => 'required|integer|between:0,365|distinct',
            'days.*.exercises' => 'present|array|max:20',
            // Each day can carry the trainer's meal plan, also on rest days with no exercises.
            'days.*.meals' => 'nullable|array|max:8', 'days.*.meals.*.meal' => 'required|in:breakfast,lunch,snack,dinner,other',
            'days.*.meals.*.text' => 'required|string|max:1500', 'days.*.meals.*.kcal' => 'nullable|integer|between:0,5000',
            'days.*.exercises.*.muscle' => 'nullable|string|max:80',
            'days.*.exercises.*.exercise_id' => 'required|string',
            'days.*.exercises.*.sets' => 'required|integer|between:1,12',
            'days.*.exercises.*.reps' => 'nullable|string|max:20',
            'days.*.exercises.*.load' => 'nullable|numeric|between:0,1000',
            'days.*.exercises.*.load_unit' => 'nullable|in:kg,lb',
            'days.*.exercises.*.duration_seconds' => 'nullable|integer|between:1,36000',
            'days.*.exercises.*.distance_meters' => 'nullable|integer|between:1,500000',
            'days.*.exercises.*.rest_seconds' => 'nullable|integer|between:0,900',
            'days.*.exercises.*.notes' => 'nullable|string|max:500',
            'days.*.exercises.*.machine_id' => 'nullable|string',
            'days.*.exercises.*.set_targets' => 'nullable|array|max:12',
            'days.*.exercises.*.set_targets.*.reps' => 'nullable|string|max:20',
            'days.*.exercises.*.set_targets.*.load' => 'nullable|numeric|between:0,1000',
            'days.*.exercises.*.set_targets.*.duration_seconds' => 'nullable|integer|between:1,36000',
            'days.*.exercises.*.set_targets.*.distance_meters' => 'nullable|integer|between:1,500000',
        ]);

        foreach ($data['days'] as $i => $day) {
            $data['days'][$i]['exercises'] ??= [];
            abort_if(! $data['days'][$i]['exercises'] && empty($day['meals']), 422, "Add an exercise or a meal to {$day['title']}.");
        }

        // Name, media and tracking type are copied from the catalog, never taken from the request.
        $ids = collect($data['days'])->pluck('exercises.*.exercise_id')->flatten()->unique();
        $catalog = Exercise::whereIn('id', $ids)->where(fn ($w) => $w->whereNull('trainer_id')->orWhere('trainer_id', $t->id))
            ->where('status', 'published')->get()->keyBy('id');
        abort_if($catalog->count() !== $ids->count(), 422, 'A selected exercise is unavailable.');
        $machineIds = collect($data['days'])->pluck('exercises.*.machine_id')->flatten()->filter()->unique();
        $machines = Machine::whereIn('id', $machineIds)->where('status', 'published')
            ->where(fn ($w) => $w->whereNull('trainer_id')->orWhere('trainer_id', $t->id))->get()->keyBy('id');
        abort_if($machines->count() !== $machineIds->count(), 422, 'A selected machine is unavailable.');
        $data['days'] = collect($data['days'])->sortBy('day_offset')->values()->map(function ($day) use ($catalog, $machines) {
            $day['exercises'] = array_map(function ($e) use ($catalog, $machines) {
                $item = $catalog[$e['exercise_id']];
                $e['muscle'] = ($e['muscle'] ?? null) ?: $item->muscle_group;
                $copied = $e + $item->only(['name', 'tracking_type', 'instructions', 'media_url', 'equipment']);
                if (! empty($e['machine_id'])) {
                    $copied['equipment'] = $machines[$e['machine_id']]->name;
                }

                return Coaching::syncSetTargets($copied);
            }, $day['exercises']);

            return $day;
        })->all();

        if ($id) {
            $program = Program::where('trainer_id', $t->id)->findOrFail($id);
            $program->update($data + ['version' => $program->version + 1]);

            return $program;
        }

        return Program::create($data + ['trainer_id' => $t->id]);
    }

    public function assign(Request $request, string $id)
    {
        $t = Access::trainer($request->user());
        $program = Program::where('trainer_id', $t->id)->findOrFail($id);
        $data = $request->validate([
            'relationship_id' => 'required|string', 'start_date' => 'required|date|after_or_equal:yesterday',
            'days' => 'nullable|array', 'days.*.day_offset' => 'required|integer|between:0,365',
            'days.*.exercises' => 'required|array', 'days.*.exercises.*.sets' => 'required|integer|between:1,12',
            'days.*.exercises.*.reps' => 'nullable|string|max:20', 'days.*.exercises.*.load' => 'nullable|numeric|between:0,1000',
            'days.*.exercises.*.set_targets' => 'nullable|array|max:12',
            'days.*.exercises.*.set_targets.*.reps' => 'nullable|string|max:20',
            'days.*.exercises.*.set_targets.*.load' => 'nullable|numeric|between:0,1000',
        ]);
        $rel = Access::relationship($request->user(), $data['relationship_id'], true);

        return Coaching::assign($program, $rel, Carbon::parse($data['start_date']), $data['days'] ?? null);
    }

    public function workoutAction(Request $request, string $id)
    {
        $t = Access::trainer($request->user());
        $workout = Workout::whereHas('assignment')->whereIn('relationship_id', Relationship::where('trainer_id', $t->id)->where('status', 'active')->select('id'))->findOrFail($id);
        $data = $request->validate([
            'action' => 'required|in:review,release,cancel,reschedule,targets', 'review' => 'required_if:action,review|nullable|string|max:2000',
            'date' => 'required_if:action,reschedule|nullable|date|after_or_equal:today',
            'exercises' => 'required_if:action,targets|array', 'exercises.*.sets' => 'required|integer|between:1,12',
            'exercises.*.reps' => 'nullable|string|max:20', 'exercises.*.load' => 'nullable|numeric|between:0,1000',
            'exercises.*.set_targets' => 'nullable|array|max:12',
            'exercises.*.set_targets.*.reps' => 'nullable|string|max:20',
            'exercises.*.set_targets.*.load' => 'nullable|numeric|between:0,1000',
        ]);
        $finished = in_array($workout->status, ['completed', 'partial']);
        abort_if($finished && $data['action'] !== 'review', 409, 'Completed results cannot be changed.');
        abort_if(! $finished && $data['action'] === 'review', 409, 'Only completed workouts can be reviewed.');

        $workout->update(match ($data['action']) {
            'review' => ['trainer_review' => $data['review']],
            'release' => ['released_at' => now(), 'status' => 'scheduled'],
            'cancel' => ['status' => 'cancelled'],
            'reschedule' => ['scheduled_date' => $data['date'], 'status' => 'scheduled'],
            'targets' => ['exercises' => $this->retarget($workout, $data['exercises'])],
        });
        Access::audit($request->user(), "workout.{$data['action']}", $workout);
        Access::notify($workout->assignment->relationship_id ? Relationship::find($workout->relationship_id)->client->user_id : 0, "Your trainer updated {$workout->title}", "/client/workouts/{$workout->id}");

        return $workout;
    }

    /** New sets / reps / load per exercise, in order. Sets already logged cannot be removed. */
    private function retarget(Workout $workout, array $targets): array
    {
        return Coaching::withTargets($workout->exercises, $targets, $workout);
    }

    public function starters()
    {
        return StarterTemplates::all();
    }

    /** Copies a ready-made plan into the trainer's own list so they can edit it before sending. */
    public function copyStarter(Request $request, string $type, string $key)
    {
        $t = Access::trainer($request->user());
        abort_unless(in_array($type, ['workout', 'diet'], true), 404);
        if ($type === 'diet') {
            app(FeatureEvaluator::class)->require($t, 'nutrition.meal_templates');

            return StarterTemplates::diet($t, $key);
        }

        return StarterTemplates::program($t, $key);
    }

    /** Sends one workout plan and/or one diet plan to several clients at once. */
    public function share(Request $request)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate([
            'relationship_ids' => 'required|array|min:1|max:100', 'relationship_ids.*' => 'required|string|distinct',
            'program_id' => 'nullable|string', 'starter_workout' => 'nullable|string',
            'meal_template_id' => 'nullable|string', 'starter_diet' => 'nullable|string',
            'start_date' => 'required_with:program_id,starter_workout|nullable|date|after_or_equal:yesterday',
            'note' => 'nullable|string|max:500',
            'days' => 'nullable|array', 'days.*.day_offset' => 'required|integer|between:0,365',
            'days.*.exercises' => 'required|array', 'days.*.exercises.*.sets' => 'required|integer|between:1,12',
            'days.*.exercises.*.reps' => 'nullable|string|max:20', 'days.*.exercises.*.load' => 'nullable|numeric|between:0,1000',
            'days.*.exercises.*.set_targets' => 'nullable|array|max:12',
            'days.*.exercises.*.set_targets.*.reps' => 'nullable|string|max:20',
            'days.*.exercises.*.set_targets.*.load' => 'nullable|numeric|between:0,1000',
        ]);
        $workout = ! empty($data['program_id']) || ! empty($data['starter_workout']);
        $diet = ! empty($data['meal_template_id']) || ! empty($data['starter_diet']);
        abort_unless($workout || $diet, 422, 'Choose a workout plan or a diet plan.');
        if ($diet) {
            app(FeatureEvaluator::class)->require($t, 'nutrition.meal_templates');
        }
        // Every client is checked before anything is sent.
        $rels = array_map(fn ($id) => Access::relationship($request->user(), $id, true), $data['relationship_ids']);

        return DB::transaction(function () use ($request, $t, $data, $rels, $workout, $diet) {
            $program = ! $workout ? null : (! empty($data['program_id'])
                ? Program::where('trainer_id', $t->id)->findOrFail($data['program_id'])
                : StarterTemplates::program($t, $data['starter_workout']));
            $template = ! $diet ? null : (! empty($data['meal_template_id'])
                ? MealTemplate::where('trainer_id', $t->id)->findOrFail($data['meal_template_id'])
                : StarterTemplates::diet($t, $data['starter_diet']));
            foreach ($rels as $rel) {
                if ($program) {
                    Coaching::assign($program, $rel, Carbon::parse($data['start_date']), $data['days'] ?? null);
                }
                if ($template) {
                    GuidanceController::give($request->user(), $template, $rel, $data['note'] ?? null);
                }
            }

            return ['clients' => count($rels)];
        });
    }

    /** Who is keeping up: each active client's workouts and food logging over the last 7 days. */
    public function tracking(Request $request)
    {
        $trainer = Access::trainer($request->user());

        $active = Relationship::where('trainer_id', $trainer->id)->where('status', 'active');
        $relationships = (clone $active)->with('client.user:id,name,photo_path')->get();
        if ($relationships->isEmpty()) {
            return collect();
        }

        $clock = now();
        $windows = $relationships->mapWithKeys(function ($rel) use ($clock) {
            $local = $clock->copy()->setTimezone($rel->client->timezone);

            return [$rel->id => ['today' => $local->toDateString(), 'from' => $local->copy()->subDays(6)->toDateString()]];
        });
        $from = $windows->min('from');
        $until = Carbon::parse($windows->max('today'))->addDay()->toDateString();
        $activeIds = (clone $active)->select('id');
        $workoutDays = Workout::whereIn('relationship_id', $activeIds)->where('status', '!=', 'cancelled')
            ->where('scheduled_date', '>=', $from)->where('scheduled_date', '<', $until)
            ->selectRaw('relationship_id, scheduled_date, status, count(*) as total')
            ->groupBy('relationship_id', 'scheduled_date', 'status')->get()->groupBy('relationship_id');
        $programs = Assignment::whereIn('relationship_id', $activeIds)->where('status', 'active')
            ->get(['relationship_id', 'name'])->groupBy('relationship_id');
        $diets = MealTemplateAssignment::whereIn('relationship_id', $activeIds)->where('status', 'active')
            ->get(['relationship_id', 'snapshot'])->groupBy('relationship_id');
        $mealDays = Meal::whereIn('client_id', (clone $active)->where('share_nutrition', true)->select('client_id'))
            ->where('eaten_on', '>=', $from)->where('eaten_on', '<', $until)->select('client_id', 'eaten_on')->distinct()->get()->groupBy('client_id');

        return $relationships->map(function ($rel) use ($windows, $workoutDays, $programs, $diets, $mealDays) {
            ['from' => $from, 'today' => $today] = $windows->get($rel->id);
            $workouts = $workoutDays->get($rel->id, collect())->filter(fn ($w) => $w->scheduled_date->toDateString() >= $from && $w->scheduled_date->toDateString() <= $today);

            return [
                'id' => $rel->id, 'name' => $rel->client->user->name, 'photo_url' => $rel->client->user->photoUrl(),
                'programs' => $programs->get($rel->id, collect())->pluck('name'),
                'diets' => $diets->get($rel->id, collect())->map(fn ($a) => $a->snapshot['name']),
                'planned' => (int) $workouts->sum('total'),
                'done' => (int) $workouts->whereIn('status', ['completed', 'partial'])->sum('total'),
                'skipped' => (int) $workouts->where('status', 'skipped')->sum('total'),
                // Past days that were never done count as missed, even during the catch-up day.
                'missed' => (int) $workouts->filter(fn ($w) => $w->status === 'missed'
                    || (in_array($w->status, ['scheduled', 'in_progress']) && $w->scheduled_date->toDateString() < $today))->sum('total'),
                'meal_days' => $rel->share_nutrition
                    ? $mealDays->get($rel->client_id, collect())->filter(fn ($m) => $m->eaten_on->toDateString() >= $from && $m->eaten_on->toDateString() <= $today)
                        ->map(fn ($m) => $m->eaten_on->toDateString())->unique()->count()
                    : null,
            ];
        })->sortByDesc(fn ($c) => $c['missed'] + $c['skipped'])->values();
    }

    // ---- packages, payment methods, availability ----

    public function packages(Request $request)
    {
        return Package::where('trainer_id', Access::trainer($request->user())->id)->latest()->get();
    }

    public function savePackage(Request $request, ?string $id = null)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate([
            'name' => 'required|string|max:100', 'description' => 'nullable|string|max:2000', 'price_minor' => 'required|integer|min:100',
            'session_count' => 'required|integer|between:0,1000', 'validity_days' => 'required|integer|between:1,1095', 'is_active' => 'boolean', 'ai_food' => 'boolean',
            'program_id' => ['nullable', 'string', Rule::exists('programs', 'id')->where('trainer_id', $t->id)],
            'meal_template_id' => ['nullable', 'string', Rule::exists('meal_templates', 'id')->where('trainer_id', $t->id)],
        ]);
        if ($id) {
            return tap(Package::where('trainer_id', $t->id)->findOrFail($id))->update($data);
        }

        return Package::create($data + ['trainer_id' => $t->id]);
    }

    public function paymentMethods(Request $request)
    {
        return PaymentMethod::where('trainer_id', Access::trainer($request->user())->id)->where('is_active', true)->get();
    }

    public function addPaymentMethod(Request $request)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate(['label' => 'required|string|max:80', 'instructions' => 'nullable|string|max:1000', 'qr' => 'nullable|image|max:2048']);
        unset($data['qr']);
        $method = PaymentMethod::create($data + ['trainer_id' => $t->id, 'qr_path' => $request->file('qr')?->store('qr', 'local')]);
        Access::audit($request->user(), 'payment_method.added', $method);

        return $method;
    }

    public function removePaymentMethod(Request $request, string $id)
    {
        $method = PaymentMethod::where('trainer_id', Access::trainer($request->user())->id)->findOrFail($id);
        $method->update(['is_active' => false]);
        Access::audit($request->user(), 'payment_method.removed', $method);

        return response()->noContent();
    }

    public function availability(Request $request)
    {
        return AvailabilityRule::where('trainer_id', Access::trainer($request->user())->id)->orderBy('weekday')->orderBy('start_time')->get();
    }

    public function saveAvailability(Request $request)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate([
            'rules' => 'present|array|max:30', 'rules.*.weekday' => 'required|integer|between:0,6',
            'rules.*.start_time' => 'required|date_format:H:i', 'rules.*.end_time' => 'required|date_format:H:i|after:rules.*.start_time',
        ]);
        DB::transaction(function () use ($t, $data) {
            AvailabilityRule::where('trainer_id', $t->id)->delete();
            foreach ($data['rules'] as $rule) {
                AvailabilityRule::create($rule + ['trainer_id' => $t->id]);
            }
        });

        return $this->availability($request);
    }

    public function payments(Request $request)
    {
        $t = Access::trainer($request->user());

        return ClientInvoice::with(['proofs', 'payments', 'relationship.client.user:id,name,photo_path'])
            ->whereHas('relationship', fn ($q) => $q->where('trainer_id', $t->id))->latest()->paginate(30)
            ->through(function ($invoice) {
                $row = $invoice->toArray();
                $row['relationship']['client']['user']['photo_url'] = $invoice->relationship->client->user->photoUrl();

                return $row;
            });
    }
}
