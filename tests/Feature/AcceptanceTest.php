<?php

namespace Tests\Feature;

use App\Domain\Entitlements\FeatureEvaluator;
use App\Models\ClientProfile;
use App\Models\CommissionEntry;
use App\Models\CreditLedger;
use App\Models\Exercise;
use App\Models\Feature;
use App\Models\Food;
use App\Models\Payment;
use App\Models\PlatformInvoice;
use App\Models\PlatformPlan;
use App\Models\Relationship;
use App\Models\TrainerFeatureOverride;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AcceptanceTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function user(string $role): User
    {
        $user = new User(['name' => ucfirst($role).' '.uniqid(), 'email' => uniqid().'@test.local', 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function trainer(): User
    {
        $user = $this->user('trainer');
        $trainer = TrainerProfile::create(['user_id' => $user->id, 'display_name' => $user->name, 'review_state' => 'approved', 'commercial_state' => 'active']);
        $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000, 'commission_bps' => 250]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(),
            'terms' => ['commission_bps' => 250, 'client_limit' => null, 'grace_days' => 0, 'billing_interval' => 'monthly']]);

        return $user;
    }

    private function client(?User $trainer = null): array
    {
        $user = $this->user('client');
        $client = ClientProfile::create(['user_id' => $user->id]);
        $rel = $trainer ? Relationship::create(['trainer_id' => $trainer->trainer->id, 'client_id' => $client->id, 'status' => 'active', 'started_at' => now()]) : null;

        return [$user, $rel];
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user->fresh());
    }

    private function program(User $trainer, string $progression = 'sequential'): string
    {
        $exercise = Exercise::where('tracking_type', 'strength')->first();
        $day = fn (int $offset) => ['title' => "Day $offset", 'day_offset' => $offset, 'exercises' => [['exercise_id' => $exercise->id, 'sets' => 1, 'reps' => '8']]];

        return $this->as($trainer)->postJson('/api/v1/trainer/programs', ['name' => 'Base', 'progression' => $progression, 'days' => [$day(0), $day(2)]])
            ->assertCreated()->json('id');
    }

    public function test_public_signup_cannot_create_super_admin(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'X', 'email' => 'x@test.local', 'password' => 'long-password-123',
            'password_confirmation' => 'long-password-123', 'role' => 'super_admin', 'accept_terms' => true])->assertStatus(422);
    }

    public function test_trainers_cannot_reach_each_others_clients(): void
    {
        $a = $this->trainer();
        $b = $this->trainer();
        [$clientB, $relB] = $this->client($b);

        $this->as($a)->getJson("/api/v1/trainer/clients/{$relB->id}")->assertNotFound();
        $this->as($a)->getJson("/api/v1/relationships/{$relB->id}/messages")->assertNotFound();
        $program = $this->program($a);
        $this->as($a)->postJson("/api/v1/trainer/programs/$program/assign", ['relationship_id' => $relB->id, 'start_date' => now()->toDateString()])->assertNotFound();
        $this->as($b)->getJson("/api/v1/trainer/clients/{$relB->id}")->assertOk();
        $this->as($clientB)->getJson('/api/v1/trainer/dashboard')->assertForbidden();
    }

    public function test_invitation_is_single_use_and_needs_consent(): void
    {
        $trainer = $this->trainer();
        $url = $this->as($trainer)->postJson('/api/v1/trainer/invitations', [])->assertOk()->json('url');
        $token = basename($url);
        [$first] = $this->client();
        [$second] = $this->client();

        $this->as($first)->postJson("/api/v1/client/invitations/$token/accept", [])->assertStatus(422);
        $this->as($first)->postJson("/api/v1/client/invitations/$token/accept", ['consent' => true])->assertSuccessful();
        $this->as($second)->postJson("/api/v1/client/invitations/$token/accept", ['consent' => true])->assertNotFound();
        $this->assertSame(1, Relationship::where('status', 'active')->count());
    }

    public function test_sequential_workout_stays_locked_until_previous_done_and_history_survives_edits(): void
    {
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        $program = $this->program($trainer);
        $this->as($trainer)->postJson("/api/v1/trainer/programs/$program/assign", ['relationship_id' => $rel->id, 'start_date' => now()->toDateString()])->assertCreated();
        [$one, $two] = $this->as($client)->getJson('/api/v1/client/workouts')->json('data.*.id') ?: [null, null];
        [$second, $first] = [$one, $two]; // listed newest first
        $set = ['status' => 'completed', 'reps' => 8, 'load' => 20, 'load_unit' => 'kg', 'client_request_id' => 'req-1'];

        $this->as($client)->putJson("/api/v1/client/workouts/$second/sets/0/0", $set)->assertStatus(409);
        $this->as($client)->putJson("/api/v1/client/workouts/$first/sets/0/0", $set)->assertSuccessful();
        $this->as($client)->putJson("/api/v1/client/workouts/$first/sets/0/0", $set)->assertOk(); // retry is not a duplicate
        $this->as($client)->putJson("/api/v1/client/workouts/$first/sets/0/0", ['client_request_id' => 'req-2'] + $set)->assertStatus(409); // stale version
        $this->as($client)->postJson("/api/v1/client/workouts/$first/finish", ['action' => 'complete'])->assertOk()->assertJsonPath('status', 'completed');
        $this->as($client)->getJson("/api/v1/client/workouts/$second")->assertJsonPath('available', true);

        Exercise::query()->update(['name' => 'Renamed']);
        $this->assertNotSame('Renamed', $this->as($client)->getJson("/api/v1/client/workouts/$first")->json('exercises.0.name'));
    }

    public function test_payment_is_pending_until_verified_and_verifying_twice_counts_once(): void
    {
        Storage::fake('local');
        $trainer = $this->trainer();
        [$client] = $this->client($trainer);
        $package = $this->as($trainer)->postJson('/api/v1/trainer/packages', ['name' => '8 sessions', 'price_minor' => 800000, 'session_count' => 8, 'validity_days' => 60])
            ->assertCreated()->json('id');
        $invoice = $this->as($client)->postJson("/api/v1/client/packages/$package")->assertCreated()->json('id');
        $proof = $this->as($client)->post("/api/v1/client/invoices/$invoice/proof",
            ['amount_minor' => 800000, 'paid_on' => now()->toDateString(), 'proof' => UploadedFile::fake()->image('p.jpg')], ['Accept' => 'application/json'])
            ->assertCreated()->json('id');

        $this->assertSame(0, Payment::count() + CreditLedger::count() + CommissionEntry::count());

        $body = ['decision' => 'verify', 'amount_minor' => 800000];
        $this->as($trainer)->postJson("/api/v1/trainer/proofs/$proof", $body)->assertSuccessful();
        $this->as($trainer)->postJson("/api/v1/trainer/proofs/$proof", $body)->assertOk();

        $this->assertSame(1, Payment::count());
        $this->assertSame(8, (int) CreditLedger::sum('delta'));
        $this->assertSame(20000, (int) CommissionEntry::sum('amount_minor')); // 2.5% of NPR 8,000
        $this->assertSame(0, PlatformInvoice::count()); // the client is never billed by Nexis
    }

    public function test_per_trainer_override_and_global_kill_switch(): void
    {
        $a = $this->trainer();
        $b = $this->trainer();
        $admin = $this->user('super_admin');
        [$clientA] = $this->client($a);
        [$clientB] = $this->client($b);
        $this->as($admin)->postJson("/api/v1/admin/trainers/{$b->trainer->id}/features", ['feature_key' => 'client.checkins', 'state' => 'disable', 'note' => 'test'])->assertOk();

        $this->as($clientA)->postJson('/api/v1/client/checkins', ['energy' => 3])->assertSuccessful();
        $this->as($clientB)->postJson('/api/v1/client/checkins', ['energy' => 3])->assertForbidden();

        TrainerFeatureOverride::query()->update(['state' => 'enable']);
        Feature::where('key', 'client.checkins')->update(['global_enabled' => false]);
        $this->assertSame('global_disabled', app(FeatureEvaluator::class)->decide($b->trainer->fresh(), 'client.checkins')['reason_code']);
        $this->as($clientA)->postJson('/api/v1/client/checkins', ['energy' => 3])->assertForbidden();
        $this->assertSame('provider_not_configured', app(FeatureEvaluator::class)->decide($a->trainer->fresh(), 'ai.food_recognition')['reason_code']);
    }

    public function test_revoked_consent_hides_data_and_ending_blocks_trainer(): void
    {
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        $this->as($client)->postJson("/api/v1/client/connections/{$rel->id}/consent", ['share_nutrition' => false, 'share_progress' => false, 'share_limitations' => false])->assertOk();
        $this->as($trainer)->getJson("/api/v1/trainer/clients/{$rel->id}")->assertOk()->assertJsonPath('meals', null)->assertJsonPath('measurements', null);
        $this->as($client)->deleteJson("/api/v1/client/connections/{$rel->id}")->assertOk();
        $this->as($trainer)->getJson("/api/v1/trainer/clients/{$rel->id}")->assertNotFound();
    }

    public function test_meal_snapshot_survives_catalog_edit_and_progress_endpoints_work(): void
    {
        [$client] = $this->client();
        $food = $this->as($client)->postJson('/api/v1/client/foods', ['name' => 'Momo', 'serving_label' => '1 plate', 'kcal' => 350])->assertCreated()->json('id');
        $this->as($client)->postJson('/api/v1/client/meals', ['eaten_on' => now()->toDateString(), 'meal_type' => 'lunch',
            'items' => [['food_id' => $food, 'servings' => 2]]])->assertCreated()->assertJsonPath('items.0.kcal', 700);
        Food::whereKey($food)->update(['kcal' => 1]);
        $this->assertEquals(700, $this->as($client)->getJson('/api/v1/client/meals')->json('0.items.0.kcal'));

        $this->as($client)->postJson('/api/v1/client/measurements', ['metric' => 'Waist', 'value' => 80, 'unit' => 'cm', 'measured_on' => now()->toDateString()])->assertCreated();
        $this->as($client)->postJson('/api/v1/client/goals', ['title' => 'Run 5 km'])->assertCreated();
        foreach (['progress', 'today', 'billing', 'connections', 'invitations', 'workouts', 'foods'] as $path) {
            $this->as($client)->getJson("/api/v1/client/$path")->assertOk();
        }
    }

    public function test_every_trainer_and_admin_listing_responds(): void
    {
        $trainer = $this->trainer();
        foreach (['dashboard', 'clients', 'invitations', 'exercises', 'programs', 'billing', 'packages', 'payment-methods', 'payments', 'availability'] as $path) {
            $this->as($trainer)->getJson("/api/v1/trainer/$path")->assertOk();
        }
        $admin = $this->user('super_admin');
        foreach (['dashboard', 'trainers', "trainers/{$trainer->trainer->id}", 'features', 'plans', 'invoices', 'catalog/exercises', 'catalog/foods', 'audit'] as $path) {
            $this->as($admin)->getJson("/api/v1/admin/$path")->assertOk();
        }
        foreach (['me', 'notifications'] as $path) {
            $this->as($trainer)->getJson("/api/v1/$path")->assertOk();
        }
        $this->as($trainer)->getJson('/api/v1/threads')->assertOk();
        $this->as($trainer)->getJson('/api/v1/appointments')->assertOk();
    }

    public function test_overlapping_bookings_are_rejected(): void
    {
        $trainer = $this->trainer();
        [, $one] = $this->client($trainer);
        [, $two] = $this->client($trainer);
        $book = fn (string $rel) => $this->as($trainer)->postJson('/api/v1/appointments',
            ['relationship_id' => $rel, 'starts_at' => now()->addDay()->setTime(9, 0)->toIso8601String(), 'minutes' => 60, 'mode' => 'online']);

        $book($one->id)->assertCreated();
        $book($two->id)->assertStatus(409);
    }
}
