<?php

namespace Tests\Feature;

use App\Models\AiConsent;
use App\Models\ClientProfile;
use App\Models\Exercise;
use App\Models\Feature;
use App\Models\Food;
use App\Models\Machine;
use App\Models\Meal;
use App\Models\SmartAiSubscription;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PersonalTrainingTest extends TestCase
{
    use RefreshDatabase;

    private function trainee(): User
    {
        $user = User::factory()->create(['role' => 'client', 'status' => 'active', 'email_verified_at' => now()]);
        ClientProfile::create(['user_id' => $user->id, 'timezone' => 'Asia/Kathmandu']);

        return $user;
    }

    private function exercise(): Exercise
    {
        return Exercise::create(['name' => 'Goblet squat', 'category' => 'strength', 'tracking_type' => 'strength', 'equipment' => 'Kettlebell', 'status' => 'published']);
    }

    public function test_custom_personal_exercises_keep_set_targets_and_are_reusable_in_a_weekly_routine(): void
    {
        $user = $this->trainee();
        $start = now('Asia/Kathmandu')->toDateString();
        $exercise = ['custom_name' => 'My incline row', 'tracking_type' => 'strength', 'equipment' => 'Dumbbell',
            'sets' => 2, 'reps' => 10, 'load' => 10, 'rest_seconds' => 60,
            'set_targets' => [['reps' => 10, 'load' => 10], ['reps' => 8, 'load' => 12]]];
        $routine = ['name' => 'Custom week', 'start_date' => $start, 'weeks' => 2, 'request_key' => 'custom-week',
            'days' => [['offset' => 0, 'title' => 'Custom pull day', 'exercises' => [$exercise]]]];

        $response = $this->actingAs($user)->postJson('/api/v1/client/personal/routines', $routine)->assertCreated()
            ->assertJsonPath('created', 2)->assertJsonPath('workouts.0.exercises.0.name', 'My incline row')
            ->assertJsonPath('workouts.0.exercises.0.set_targets.1.reps', '8');
        $this->assertSame($response->json('workouts.0.exercises.0.exercise_id'), $response->json('workouts.1.exercises.0.exercise_id'));
        $this->assertSame(12, $response->json('workouts.0.exercises.0.set_targets.1.load'));
        $this->assertSame(2, Workout::where('client_id', $user->client->id)->count());
        $this->assertSame(0, Exercise::where('name', 'My incline row')->count());
        $id = $response->json('workouts.0.id');
        $this->postJson("/api/v1/client/personal/workouts/$id", ['action' => 'edit', 'day' => ['title' => 'Retitled', 'scheduled_date' => $start, 'exercises' => $response->json('workouts.0.exercises')]])->assertOk()->assertJsonPath('exercises.0.name', 'My incline row');
    }

    public function test_custom_food_can_be_planned_with_a_meal_name_and_time(): void
    {
        $user = $this->trainee();
        $food = $this->actingAs($user)->postJson('/api/v1/client/foods', ['name' => 'Homemade snack', 'serving_label' => '1 bowl', 'kcal' => 150])->assertCreated()->json('id');
        $body = ['planned_on' => now('Asia/Kathmandu')->toDateString(), 'meal_type' => 'snack', 'title' => 'Afternoon snack', 'planned_time' => '15:30', 'items' => [['food_id' => $food, 'servings' => 2]]];

        $this->postJson('/api/v1/client/personal/meals', $body)->assertCreated()->assertJsonPath('title', 'Afternoon snack')->assertJsonPath('planned_time', '15:30')->assertJsonPath('items.0.kcal', 300);
        $this->assertDatabaseHas('personal_meal_plans', ['client_id' => $user->client->id, 'title' => 'Afternoon snack', 'planned_time' => '15:30']);
    }

    public function test_unconnected_trainee_can_plan_log_and_complete_own_workout(): void
    {
        $user = $this->trainee();
        $other = $this->trainee();
        $ex = $this->exercise();
        $date = now('Asia/Kathmandu')->toDateString();
        $this->actingAs($user)->getJson('/api/v1/client/personal/library?q=goblet')->assertOk()->assertJsonFragment(['id' => $ex->id]);
        $payload = ['days' => [['title' => 'Leg day', 'scheduled_date' => $date, 'client_id' => $other->client->id,
            'exercises' => [['exercise_id' => $ex->id, 'sets' => 1, 'reps' => 10, 'name' => 'Fake name']]]]];
        $id = $this->postJson('/api/v1/client/personal/workouts', $payload)->assertCreated()
            ->assertJsonPath('0.client_id', $user->client->id)->assertJsonPath('0.relationship_id', null)
            ->assertJsonPath('0.exercises.0.name', 'Goblet squat')->json('0.id');
        $this->getJson('/api/v1/client/today')->assertOk()->assertJsonPath('workout.id', $id);
        $this->actingAs($other)->getJson("/api/v1/client/workouts/$id")->assertNotFound();
        $this->postJson("/api/v1/client/personal/workouts/$id", ['action' => 'cancel'])->assertNotFound();
        $this->actingAs($user)->getJson("/api/v1/client/workouts/$id")->assertOk()->assertJsonPath('available', true);
        $this->postJson("/api/v1/client/personal/workouts/$id", ['action' => 'edit', 'day' => ['title' => 'Updated legs', 'scheduled_date' => $date, 'exercises' => [['exercise_id' => $ex->id, 'sets' => 1, 'reps' => 10]]]])->assertOk()->assertJsonPath('title', 'Updated legs');
        $this->postJson("/api/v1/client/workouts/$id/start")->assertOk();
        $this->putJson("/api/v1/client/workouts/$id/sets/0/0", ['status' => 'completed', 'reps' => 10, 'load' => 8, 'load_unit' => 'kg', 'client_request_id' => 'personal-1'])->assertCreated();
        $this->postJson("/api/v1/client/personal/workouts/$id", ['action' => 'cancel'])->assertStatus(409);
        $this->postJson("/api/v1/client/workouts/$id/finish", ['action' => 'complete'])->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('points_earned', 0);
        $this->getJson('/api/v1/client/progress')->assertOk()->assertJsonPath('workouts_completed', 1)->assertJsonPath('session_stats.volume_kg', 80);
        $this->getJson('/api/v1/client/personal/analytics')->assertOk()->assertJsonPath('0.personal_best.value', 8);
        $this->getJson("/api/v1/workouts/$id/posts")->assertNotFound();
    }

    public function test_machine_filter_and_calendar_only_return_allowed_records(): void
    {
        $user = $this->trainee();
        $other = $this->trainee();
        $ex = $this->exercise();
        $machine = Machine::create(['name' => 'Test kettlebell station', 'status' => 'published']);
        $machine->exercises()->attach($ex->id);
        $this->actingAs($user)->getJson("/api/v1/client/personal/library?machine_id={$machine->id}")
            ->assertOk()->assertJsonCount(1, 'exercises.data')->assertJsonPath('exercises.data.0.id', $ex->id);
        $date = now('Asia/Kathmandu')->addDay()->toDateString();
        $id = $this->postJson('/api/v1/client/personal/workouts', ['days' => [['title' => 'Future workout', 'scheduled_date' => $date, 'exercises' => [['exercise_id' => $ex->id, 'sets' => 2, 'reps' => 8]]]]])->assertCreated()->json('0.id');
        $this->getJson("/api/v1/client/workouts/$id")->assertOk()->assertJsonPath('available', false);
        $this->postJson("/api/v1/client/workouts/$id/start")->assertStatus(409);
        $this->getJson("/api/v1/client/personal/calendar?from=$date")->assertOk()->assertJsonPath('workouts.0.id', $id);
        $this->actingAs($other)->getJson("/api/v1/client/personal/calendar?from=$date")->assertOk()->assertJsonCount(0, 'workouts');
    }

    public function test_personal_meal_plan_is_not_intake_until_confirmed(): void
    {
        $user = $this->trainee();
        $other = $this->trainee();
        $food = Food::create(['name' => 'Rice', 'serving_label' => '100 g', 'kcal' => 130, 'status' => 'published']);
        $date = now('Asia/Kathmandu')->toDateString();
        $id = $this->actingAs($user)->postJson('/api/v1/client/personal/meals', ['planned_on' => $date, 'meal_type' => 'lunch',
            'items' => [['food_id' => $food->id, 'servings' => 2, 'kcal' => 1]]])->assertCreated()->assertJsonPath('items.0.kcal', 260)->json('id');
        $this->assertSame(0, Meal::count());
        $this->actingAs($other)->postJson("/api/v1/client/personal/meals/$id/log")->assertNotFound();
        $this->actingAs($user)->postJson("/api/v1/client/personal/meals/$id/log")->assertCreated()->assertJsonPath('items.0.kcal', 260);
        $this->postJson("/api/v1/client/personal/meals/$id/log")->assertStatus(409);
        $this->assertSame(1, Meal::count());
    }

    public function test_daily_food_diary_is_complete_and_private(): void
    {
        $user = $this->trainee();
        $other = $this->trainee();
        $date = now('Asia/Kathmandu')->toDateString();
        $items = [['name' => 'Recorded food', 'kcal' => 10, 'servings' => 1]];
        for ($i = 0; $i < 65; $i++) {
            Meal::create(['client_id' => $user->client->id, 'eaten_on' => $date, 'meal_type' => 'snack', 'items' => $items]);
        }
        Meal::create(['client_id' => $other->client->id, 'eaten_on' => $date, 'meal_type' => 'lunch', 'items' => $items]);
        $this->actingAs($user)->getJson('/api/v1/client/meals')->assertOk()->assertJsonCount(60);
        $this->getJson("/api/v1/client/meals?date=$date")->assertOk()->assertJsonCount(65);
        $this->getJson('/api/v1/client/meals?date=invalid')->assertUnprocessable();
        $this->actingAs($other)->getJson("/api/v1/client/meals?date=$date")->assertOk()->assertJsonCount(1);
    }

    public function test_ai_schedule_requires_subscription_and_review_and_cannot_apply_twice(): void
    {
        $user = $this->trainee();
        $other = $this->trainee();
        $ex = $this->exercise();
        $start = now('Asia/Kathmandu')->addDay()->toDateString();
        config(['providers.ai.key' => 'test', 'providers.ai.model' => 'test-model']);
        Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode([
            'days' => [['date' => $start, 'title' => 'Practice', 'exercises' => [['i' => 0, 'sets' => 2, 'reps' => 8]]]],
        ])]]], 'usage' => ['prompt_tokens' => 123, 'completion_tokens' => 45]])]);
        $payload = ['start_date' => $start, 'sessions' => 1, 'exercise_ids' => [$ex->id]];
        $this->actingAs($user)->postJson('/api/v1/client/smart-ai/schedule', $payload)->assertForbidden();
        Http::assertNothingSent();
        foreach ([$user, $other] as $u) {
            SmartAiSubscription::create(['client_id' => $u->client->id, 'amount_minor' => 100000, 'currency' => 'NPR', 'paid_on' => now(), 'proof_path' => 'fake', 'status' => 'active', 'starts_at' => now(), 'expires_at' => now()->addMonth()]);
            AiConsent::create(['client_id' => $u->client->id, 'purpose' => 'smart_ai', 'granted_at' => now()]);
        }
        $id = $this->actingAs($user)->postJson('/api/v1/client/smart-ai/schedule', $payload)->assertCreated()
            ->assertJsonPath('output.days.0.exercises.0.name', 'Goblet squat')->assertJsonPath('tokens_in', 123)->json('id');
        $this->assertSame(0, Workout::count());
        $this->actingAs($other)->postJson("/api/v1/client/smart-ai/schedule/$id/approve")->assertNotFound();
        $this->actingAs($user)->postJson("/api/v1/client/smart-ai/schedule/$id/approve")->assertCreated()->assertJsonPath('0.source', 'ai');
        $this->postJson("/api/v1/client/smart-ai/schedule/$id/approve")->assertStatus(409);
        $this->assertSame(1, Workout::count());
        Http::assertSentCount(1);
    }

    public function test_ai_progress_uses_only_own_data_and_respects_feature_switch(): void
    {
        $u = $this->trainee();
        $profile = $u->client;
        SmartAiSubscription::create(['client_id' => $profile->id, 'amount_minor' => 100000, 'currency' => 'NPR', 'paid_on' => now(), 'proof_path' => 'fake', 'status' => 'active', 'starts_at' => now(), 'expires_at' => now()->addMonth()]);
        AiConsent::create(['client_id' => $profile->id, 'purpose' => 'smart_ai', 'granted_at' => now()]);
        config(['providers.ai.key' => 'test', 'providers.ai.model' => 'test-model']);
        Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(['title' => 'Progress', 'sections' => [['heading' => 'Activity', 'items' => ['No activity logged yet']]]])]]]])]);
        Feature::updateOrCreate(['key' => 'ai.progress_summary'], ['category' => 'AI', 'label' => 'Progress summary', 'released' => true, 'global_enabled' => false, 'default_enabled' => false]);
        $this->actingAs($u)->postJson('/api/v1/client/smart-ai/ask', ['type' => 'progress'])->assertForbidden();
        Http::assertNothingSent();
        Feature::where('key', 'ai.progress_summary')->update(['global_enabled' => true]);
        $this->postJson('/api/v1/client/smart-ai/ask', ['type' => 'progress'])->assertCreated()->assertJsonPath('output.title', 'Progress');
        Http::assertSent(fn ($request) => str_contains($request['messages'][1]['content'], 'workout_status_counts') && ! str_contains($request['messages'][1]['content'], $u->email));
    }
}
