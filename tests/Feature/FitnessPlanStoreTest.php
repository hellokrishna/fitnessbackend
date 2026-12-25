<?php

namespace Tests\Feature;

use App\Models\ClientProfile;
use App\Models\Exercise;
use App\Models\FitnessPlanPurchase;
use App\Models\FitnessPlanRun;
use App\Models\Food;
use App\Models\Meal;
use App\Models\PersonalMealPlan;
use App\Models\PlatformPlan;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FitnessPlanStoreTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active', 'email_verified_at' => now()]);
        if ($role === 'client') {
            ClientProfile::create(['user_id' => $user->id]);
        }
        if ($role === 'trainer') {
            $trainer = TrainerProfile::create(['user_id' => $user->id, 'display_name' => $user->name, 'review_state' => 'approved', 'commercial_state' => 'active']);
            $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000]);
            TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addYear(), 'terms' => ['client_limit' => null, 'grace_days' => 0]]);
        }

        return $user;
    }

    private function payload(int $price = 0): array
    {
        $ex = Exercise::create(['name' => 'Plan squat', 'category' => 'strength', 'tracking_type' => 'strength', 'status' => 'published']);
        $food = Food::create(['name' => 'Plan curd', 'serving_label' => 'bowl', 'kcal' => 100, 'status' => 'published']);

        return ['title' => 'Four-week sample', 'description' => 'Flexible plan', 'level' => 'beginner', 'price_minor' => $price,
            'workouts' => [['offset' => 0, 'title' => 'Day A', 'exercises' => [['exercise_id' => $ex->id, 'sets' => 2, 'reps' => 8, 'rest_seconds' => 90]]]],
            'meals' => [['offset' => 0, 'meal_type' => 'breakfast', 'items' => [['food_id' => $food->id, 'servings' => 1]]]]];
    }

    public function test_free_plan_is_owned_reusable_and_customizable_without_rewriting_history(): void
    {
        $admin = $this->person('super_admin');
        $user = $this->person('client');
        $other = $this->person('client');
        $payload = $this->payload();
        $id = $this->actingAs($admin)->postJson('/api/v1/admin/fitness-plans/listings', $payload)->assertCreated()->assertJsonPath('status', 'published')->json('id');
        $this->actingAs($user)->getJson('/api/v1/client/fitness-plans')->assertOk()->assertJsonMissingPath('plans.data.0.content');
        $purchase = $this->postJson("/api/v1/client/fitness-plans/$id/buy", ['expected_price_minor' => 0, 'accept' => true])->assertCreated()->assertJsonPath('status', 'owned')->json('id');
        $this->postJson("/api/v1/client/fitness-plans/$id/buy", ['expected_price_minor' => 0, 'accept' => true])->assertCreated()->assertJsonPath('id', $purchase);
        $this->actingAs($other)->getJson("/api/v1/client/fitness-plans/mine/$purchase")->assertNotFound();
        $this->actingAs($user)->getJson("/api/v1/client/fitness-plans/mine/$purchase")->assertOk()->assertJsonPath('content.workouts.0.title', 'Day A');
        $start = now($user->client->timezone)->toDateString();
        $path = "/api/v1/client/fitness-plans/mine/$purchase";
        $this->postJson("$path/activate", ['start_date' => $start])->assertCreated()->assertJsonPath('run.workout_count', 4)->assertJsonPath('run.meal_count', 4);
        $this->postJson("$path/activate", ['start_date' => $start])->assertCreated()->assertJsonPath('retried', true);
        $this->postJson("$path/activate", ['start_date' => now($user->client->timezone)->addDay()->toDateString()])->assertConflict();
        $payload['workouts'][0]['title'] = 'My updated day';
        $payload['workouts'][0]['exercises'][0]['load'] = 5;
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('content.workouts.0.title', 'My updated day');
        $second = now($user->client->timezone)->addDays(28)->toDateString();
        $this->postJson("$path/activate", ['start_date' => $second])->assertCreated()->assertJsonPath('run.workout_count', 4);
        $this->assertSame(4, Workout::where('title', 'Day A')->count());
        $this->assertSame(4, Workout::where('title', 'My updated day')->count());
        $this->assertSame(8, PersonalMealPlan::count());
        $this->assertSame(0, Meal::count());
        $this->assertEquals(5, Workout::where('title', 'My updated day')->first()->exercises[0]['load']);
        $meal = PersonalMealPlan::whereDate('planned_on', $start)->firstOrFail();
        $this->postJson("/api/v1/client/personal/meals/{$meal->id}/log", ['servings' => [2]])->assertCreated()->assertJsonPath('items.0.kcal', 200);
        $this->assertSame(2, FitnessPlanRun::count());
        $this->assertSame(1, FitnessPlanPurchase::count());
        $this->actingAs($admin)->postJson("/api/v1/admin/fitness-plans/listings/$id/status", ['status' => 'archived'])->assertOk();
        $this->actingAs($user)->getJson($path)->assertOk();
    }

    public function test_all_guidance_sources_coexist_and_disconnection_keeps_history(): void
    {
        $admin = $this->person('super_admin');
        $user = $this->person('client');
        $other = $this->person('client');
        $coach = $this->person('trainer');
        $payload = $this->payload();
        $date = now($user->client->timezone)->toDateString();
        $listing = $this->actingAs($admin)->postJson('/api/v1/admin/fitness-plans/listings', $payload)->assertCreated()->json('id');
        $purchase = $this->actingAs($user)->postJson("/api/v1/client/fitness-plans/$listing/buy", ['expected_price_minor' => 0, 'accept' => true])->assertCreated()->json('id');
        $this->postJson("/api/v1/client/fitness-plans/mine/$purchase/activate", ['start_date' => $date])->assertCreated();
        $this->getJson('/api/v1/client/personal/overview')->assertOk()->assertJsonPath('plans_owned', 1)->assertJsonPath('active_cycles', 1);
        $exercises = $payload['workouts'][0]['exercises'];
        $base = ['client_id' => $user->client->id, 'sequence_index' => 0, 'scheduled_date' => $date, 'exercises' => $exercises];
        $older = Workout::create(['title' => 'Older manual workout', 'source' => 'personal', 'scheduled_date' => now($user->client->timezone)->subDay()->toDateString()] + $base);
        $manual = Workout::create(['title' => 'Manual today', 'source' => 'personal'] + $base);
        $ai = Workout::create(['title' => 'AI today', 'source' => 'ai'] + $base);
        $relationship = \App\Models\Relationship::create(['trainer_id' => $coach->trainer->id, 'client_id' => $user->client->id, 'status' => 'active', 'started_at' => now()]);
        $program = \App\Models\Program::create(['trainer_id' => $coach->trainer->id, 'name' => 'Coach plan', 'progression' => 'calendar', 'days' => []]);
        $assignment = \App\Models\Assignment::create(['relationship_id' => $relationship->id, 'program_id' => $program->id, 'program_version' => 1, 'name' => 'Coach plan', 'progression' => 'calendar', 'start_date' => $date]);
        $guided = Workout::create(['title' => 'Coach today', 'relationship_id' => $relationship->id, 'assignment_id' => $assignment->id] + $base);
        \App\Models\SmartAiSubscription::create(['client_id' => $user->client->id, 'amount_minor' => 100000, 'currency' => 'NPR', 'paid_on' => now(), 'proof_path' => 'test', 'status' => 'active', 'starts_at' => now(), 'expires_at' => now()->addMonth()]);
        $this->getJson('/api/v1/client/today')->assertOk()->assertJsonCount(5, 'available_workouts')
            ->assertJsonPath('workout.scheduled_date', $date)->assertJsonPath('fitness_workspace.plans_owned', 1);
        $this->assertNotNull($this->getJson('/api/v1/client/personal/overview')->json('ai_active_until'));
        $this->getJson('/api/v1/client/workouts?period=today&origin=personal')->assertOk()->assertJsonPath('data.0.id', $manual->id)->assertJsonPath('total', 1);
        $this->getJson('/api/v1/client/workouts?period=today&origin=ai')->assertOk()->assertJsonPath('data.0.id', $ai->id);
        $this->getJson('/api/v1/client/workouts?period=today&origin=trainer')->assertOk()->assertJsonPath('data.0.id', $guided->id);
        $this->getJson('/api/v1/client/workouts?period=today&origin=ready')->assertOk()->assertJsonPath('total', 1);
        $older->update(['status' => 'in_progress', 'started_at' => now()]);
        $this->getJson('/api/v1/client/today')->assertOk()->assertJsonPath('workout.id', $older->id);
        $this->getJson("/api/v1/client/personal/calendar?from=$date&days=1&kind=meals")->assertOk()->assertJsonCount(0, 'workouts')->assertJsonCount(1, 'meals');
        $this->getJson("/api/v1/client/personal/calendar?from=$date&days=1&kind=workouts")->assertOk()->assertJsonCount(4, 'workouts')->assertJsonCount(0, 'meals');
        $relationship->update(['status' => 'ended', 'ended_at' => now()]);
        $this->getJson('/api/v1/client/workouts?period=available&origin=trainer')->assertOk()->assertJsonPath('total', 0);
        $guided->update(['status' => 'completed', 'completed_at' => now()]);
        $this->getJson('/api/v1/client/workouts?period=history&origin=trainer')->assertOk()->assertJsonPath('data.0.id', $guided->id);
        $this->actingAs($other)->getJson('/api/v1/client/personal/overview')->assertOk()->assertJsonPath('plans_owned', 0)->assertJsonPath('ai_active_until', null);
        $this->getJson('/api/v1/client/workouts?period=all')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_trainer_submission_and_paid_proof_require_admin_approval(): void
    {
        Storage::fake('local');
        $trainer = $this->person('trainer');
        $admin = $this->person('super_admin');
        $user = $this->person('client');
        $id = $this->actingAs($trainer)->postJson('/api/v1/trainer/fitness-plans/listings', $this->payload(25000))->assertCreated()->assertJsonPath('status', 'pending')->json('id');
        $this->postJson("/api/v1/trainer/fitness-plans/listings/$id/status", ['status' => 'published'])->assertForbidden();
        $this->actingAs($user)->getJson('/api/v1/client/fitness-plans')->assertOk()->assertJsonMissing(['id' => $id]);
        $this->actingAs($admin)->postJson("/api/v1/admin/fitness-plans/listings/$id/status", ['status' => 'published'])->assertOk();
        $this->postJson('/api/v1/admin/fitness-plans/settings', ['instructions' => 'Test bank transfer'])->assertOk();
        $this->actingAs($user)->postJson("/api/v1/client/fitness-plans/$id/buy", ['expected_price_minor' => 0, 'accept' => true])->assertConflict();
        $p = $this->post("/api/v1/client/fitness-plans/$id/buy", ['expected_price_minor' => 25000, 'accept' => '1', 'paid_on' => now()->toDateString(), 'proof' => UploadedFile::fake()->create('proof.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('status', 'submitted')->json('id');
        $this->getJson("/api/v1/client/fitness-plans/mine/$p")->assertNotFound();
        $this->postJson("/api/v1/client/fitness-plans/mine/$p/activate", ['start_date' => now()->toDateString()])->assertNotFound();
        $this->actingAs($trainer)->postJson("/api/v1/admin/fitness-plans/payments/$p/review", ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($admin)->postJson("/api/v1/admin/fitness-plans/payments/$p/review", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'owned');
        $this->postJson("/api/v1/admin/fitness-plans/payments/$p/review", ['decision' => 'approve'])->assertConflict();
        $this->actingAs($user)->getJson("/api/v1/client/fitness-plans/mine/$p")->assertOk();
        $this->actingAs($trainer)->getJson('/api/v1/trainer/fitness-plans')->assertOk()->assertJsonPath('sales.data.0.amount_minor', 25000)->assertJsonMissingPath('sales.data.0.buyer')->assertJsonMissingPath('sales.data.0.proof_path');
    }
}
