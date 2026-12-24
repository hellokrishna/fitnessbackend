<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\ClientProfile;
use App\Models\CommissionStatement;
use App\Models\Meal;
use App\Models\MealTemplateAssignment;
use App\Models\PlatformPlan;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SpeedAndValidationTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function signUp(array $with = [])
    {
        return $this->withHeader('Referer', config('nexis.frontend_url'))->postJson('/api/v1/auth/register', $with + [
            'name' => 'Asha Rai', 'email' => 'asha@example.com', 'role' => 'trainer', 'accept_terms' => true,
            'password' => 'password-1234', 'password_confirmation' => 'password-1234',
        ]);
    }

    public function test_me_does_not_query_once_per_feature(): void
    {
        $this->signUp()->assertCreated();
        $user = User::where('email', 'asha@example.com')->firstOrFail();

        DB::enableQueryLog();
        $this->actingAs($user)->getJson('/api/v1/me')->assertOk();

        $this->assertLessThan(20, count(DB::getQueryLog()));
        $this->assertInstanceOf(TrainerProfile::class, $user->trainer);
    }

    public function test_sign_up_rejects_bad_input(): void
    {
        $this->signUp(['name' => '1'])->assertJsonValidationErrors('name');
        $this->signUp(['password_confirmation' => 'something-else'])->assertJsonValidationErrors('password');
        $this->signUp()->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->signUp(['email' => 'ASHA@Example.com'])->assertJsonValidationErrors('email');
    }

    private function verifiedUser(string $role): User
    {
        $user = User::factory()->make();
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function activeTrainer(): User
    {
        $user = $this->verifiedUser('trainer');
        $trainer = TrainerProfile::create(['user_id' => $user->id, 'display_name' => $user->name, 'review_state' => 'approved', 'commercial_state' => 'active']);
        $plan = PlatformPlan::create(['name' => 'Performance test', 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(), 'terms' => ['grace_days' => 0]]);

        return $user;
    }

    private function connectedClient(User $trainer, string $timezone = 'Asia/Kathmandu', bool $shareNutrition = true): array
    {
        $user = $this->verifiedUser('client');
        $client = ClientProfile::create(['user_id' => $user->id, 'timezone' => $timezone]);
        $rel = Relationship::create(['trainer_id' => $trainer->trainer->id, 'client_id' => $client->id, 'status' => 'active', 'share_nutrition' => $shareNutrition]);

        return [$user, $rel];
    }

    private function assignment(Relationship $rel, string $progression = 'sequential'): Assignment
    {
        $program = Program::create(['trainer_id' => $rel->trainer_id, 'name' => 'Strength', 'progression' => $progression, 'days' => []]);

        return Assignment::create(['relationship_id' => $rel->id, 'program_id' => $program->id, 'program_version' => 1, 'name' => $program->name, 'progression' => $progression, 'start_date' => now()->toDateString()]);
    }

    private function workout(Relationship $rel, Assignment $assignment, int $sequence, string $date, string $status = 'scheduled', array $extra = []): Workout
    {
        return Workout::create($extra + ['relationship_id' => $rel->id, 'client_id' => $rel->client_id, 'assignment_id' => $assignment->id, 'sequence_index' => $sequence, 'title' => 'Training', 'scheduled_date' => $date, 'status' => $status, 'exercises' => []]);
    }

    private function measuredGet(User $user, string $url): array
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user->fresh());
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->getJson($url)->assertOk();

            return [$response, count(DB::getQueryLog())];
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_tracking_and_client_list_query_counts_do_not_grow_per_trainee(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 02:00:00', 'UTC'));
        $trainer = $this->activeTrainer();
        [, $rel] = $this->connectedClient($trainer);
        $assignment = $this->assignment($rel);
        $this->workout($rel, $assignment, 0, '2026-12-22', 'completed', ['completed_at' => now()]);
        $this->workout($rel, $assignment, 1, '2026-12-23');
        $this->workout($rel, $assignment, 2, '2026-12-24', 'skipped');
        $this->workout($rel, $assignment, 3, '2026-12-24', 'cancelled');
        $this->workout($rel, $assignment, 4, '2026-12-17', 'partial');
        MealTemplateAssignment::create(['relationship_id' => $rel->id, 'snapshot' => ['name' => 'Meal plan']]);
        foreach (['2026-12-23', '2026-12-23', '2026-12-24'] as $date) {
            Meal::create(['client_id' => $rel->client_id, 'eaten_on' => $date, 'meal_type' => 'lunch', 'items' => []]);
        }

        [$tracking, $smallTracking] = $this->measuredGet($trainer, '/api/v1/trainer/tracking');
        $tracking->assertJsonPath('0.planned', 3)->assertJsonPath('0.done', 1)->assertJsonPath('0.missed', 1)
            ->assertJsonPath('0.skipped', 1)->assertJsonPath('0.meal_days', 2)->assertJsonPath('0.programs.0', 'Strength')->assertJsonPath('0.diets.0', 'Meal plan');
        [$roster, $smallRoster] = $this->measuredGet($trainer, '/api/v1/trainer/clients?per_page=100');
        $this->assertNotNull($roster->json('data.0.last_workout_at'));

        [, $private] = $this->connectedClient($trainer, 'America/Los_Angeles', false);
        $privateAssignment = $this->assignment($private);
        $this->workout($private, $privateAssignment, 0, '2026-12-17', 'completed');
        $this->workout($private, $privateAssignment, 1, '2026-12-24', 'scheduled');
        Meal::create(['client_id' => $private->client_id, 'eaten_on' => '2026-12-23', 'meal_type' => 'lunch', 'items' => []]);
        for ($i = 0; $i < 18; $i++) {
            $this->connectedClient($trainer);
        }
        $this->connectedClient($this->activeTrainer());

        [$tracking, $largeTracking] = $this->measuredGet($trainer, '/api/v1/trainer/tracking');
        [$roster, $largeRoster] = $this->measuredGet($trainer, '/api/v1/trainer/clients?per_page=100');
        $tracking->assertJsonCount(20);
        $roster->assertJsonCount(20, 'data');
        $privateRow = collect($tracking->json())->firstWhere('id', $private->id);
        $this->assertSame(1, $privateRow['planned']);
        $this->assertNull($privateRow['meal_days']);
        $this->assertLessThanOrEqual($smallTracking + 1, $largeTracking);
        $this->assertLessThanOrEqual($smallRoster + 1, $largeRoster);
    }

    public function test_today_preserves_calendar_and_sequential_availability_without_loading_history(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 02:00:00', 'UTC'));
        [$client, $rel] = $this->connectedClient($this->activeTrainer());
        $assignment = $this->assignment($rel);
        $first = $this->workout($rel, $assignment, 0, '2026-12-25');
        $second = $this->workout($rel, $assignment, 1, '2026-12-24');
        $this->actingAs($client->fresh())->getJson('/api/v1/client/today')->assertOk()->assertJsonPath('workout.id', $first->id)->assertJsonPath('next', null);
        $first->update(['status' => 'completed']);
        $this->getJson('/api/v1/client/today')->assertOk()->assertJsonPath('workout.id', $second->id);
        $second->update(['status' => 'completed']);

        $calendar = $this->assignment($rel, 'calendar');
        $future = $this->workout($rel, $calendar, 0, '2026-12-26');
        $this->getJson('/api/v1/client/today')->assertOk()->assertJsonPath('workout', null)->assertJsonPath('next.id', $future->id)->assertJsonPath('has_program', true);
        $future->update(['released_at' => now()]);
        $this->getJson('/api/v1/client/today')->assertOk()->assertJsonPath('workout.id', $future->id);
        $calendar->update(['status' => 'paused']);
        $this->getJson('/api/v1/client/today')->assertOk()->assertJsonPath('workout', null)->assertJsonPath('has_program', true);
    }

    public function test_public_discovery_and_admin_list_preserve_current_billing_eligibility(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 02:00:00', 'UTC'));
        $admin = $this->verifiedUser('super_admin');
        $active = $this->activeTrainer()->trainer;
        $grace = $this->activeTrainer()->trainer;
        $expired = $this->activeTrainer()->trainer;
        $overdue = $this->activeTrainer()->trainer;
        foreach ([$active, $grace, $expired, $overdue] as $trainer) {
            $trainer->update(['listed' => true]);
        }
        TrainerSubscription::where('trainer_id', $grace->id)->update(['ends_at' => now()->subDay(), 'terms' => json_encode(['grace_days' => 3])]);
        TrainerSubscription::where('trainer_id', $expired->id)->update(['ends_at' => now()->subDay()]);
        CommissionStatement::create(['trainer_id' => $overdue->id, 'number' => 'TEST-1', 'currency' => 'NPR', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'amount_minor' => 1000, 'due_on' => '2026-12-20', 'generated_by' => $admin->id]);

        $public = $this->getJson('/api/v1/public/trainers')->assertOk();
        $this->assertEqualsCanonicalizing([$active->id, $grace->id], array_column($public->json(), 'id'));
        $overdue->user->forceFill(['status' => 'suspended'])->save();
        $this->getJson('/api/v1/public/trainers/'.$overdue->id)->assertNotFound();

        [$adminList] = $this->measuredGet($admin, '/api/v1/admin/trainers');
        $states = collect($adminList->json('data'))->pluck('state', 'id');
        $this->assertSame('active', $states->get($active->id));
        $this->assertSame('grace', $states->get($grace->id));
        $this->assertSame('expired', $states->get($expired->id));
    }
}
