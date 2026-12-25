<?php

namespace Tests\Feature;

use App\Domain\Reminders;
use App\Models\AiConsent;
use App\Models\ClientProfile;
use App\Models\Exercise;
use App\Models\Food;
use App\Models\Meal;
use App\Models\Measurement;
use App\Models\Notice;
use App\Models\PersonalMealPlan;
use App\Models\SmartAiSubscription;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WeeklyFitnessTest extends TestCase
{
    use RefreshDatabase;

    private function client(): User
    {
        $u = User::factory()->create(['role' => 'client', 'status' => 'active', 'email_verified_at' => now()]);
        ClientProfile::create(['user_id' => $u->id, 'timezone' => 'Asia/Kathmandu']);

        return $u;
    }

    private function exercise(): Exercise
    {
        return Exercise::create(['name' => 'Test Goblet Squat', 'category' => 'strength', 'tracking_type' => 'strength', 'status' => 'published']);
    }

    private function createSession(User $u, int $sets = 2): string
    {
        return $this->actingAs($u)->postJson('/api/v1/client/personal/workouts', ['days' => [[
            'title' => 'Test workout', 'scheduled_date' => now('Asia/Kathmandu')->toDateString(),
            'exercises' => [['exercise_id' => $this->exercise()->id, 'sets' => $sets, 'reps' => 10, 'rest_seconds' => 60]],
        ]]])->assertCreated()->json('0.id');
    }

    public function test_weekly_routine_can_repeat_different_days_and_retry_without_duplicates(): void
    {
        $u = $this->client();
        $other = $this->client();
        $ex = $this->exercise();
        $start = now('Asia/Kathmandu')->toDateString();
        $day = fn ($offset, $title) => ['offset' => $offset, 'title' => $title, 'reminder_time' => '07:15', 'exercises' => [['exercise_id' => $ex->id, 'sets' => 3, 'reps' => 8, 'rest_seconds' => 90]]];
        $payload = ['name' => 'My week', 'start_date' => $start, 'weeks' => 2, 'request_key' => 'test-week', 'days' => [$day(0, 'Upper'), $day(3, 'Lower')]];
        $res = $this->actingAs($u)->postJson('/api/v1/client/personal/routines', $payload)->assertCreated()->assertJsonPath('created', 4);
        $id = $res->json('routine.id');
        $res->assertJsonPath('workouts.0.reminder_time', '07:15')->assertJsonPath('workouts.1.title', 'Lower');
        $this->postJson('/api/v1/client/personal/routines', $payload)->assertOk()->assertJsonPath('retried', true);
        $this->postJson("/api/v1/client/personal/routines/$id/schedule", ['start_date' => $start, 'weeks' => 2])->assertOk()->assertJsonPath('existing', 4)->assertJsonPath('created', 0);
        $this->actingAs($other)->postJson("/api/v1/client/personal/routines/$id/schedule", ['start_date' => $start, 'weeks' => 1])->assertNotFound();
        $this->assertSame(4, Workout::where('client_id', $u->client->id)->count());
    }

    public function test_timer_persists_rest_and_pauses_and_freezes_session_energy(): void
    {
        $this->travelTo(Carbon::parse('2026-12-25 12:00:00', 'Asia/Kathmandu'));
        $u = $this->client();
        Measurement::create(['client_id' => $u->client->id, 'metric' => 'Body weight', 'unit' => 'kg', 'value' => 80, 'measured_on' => now('Asia/Kathmandu')->toDateString()]);
        $id = $this->createSession($u);
        $this->postJson("/api/v1/client/workouts/$id/start")->assertOk();
        $this->travel(60)->seconds();
        $set = fn ($index) => $this->putJson("/api/v1/client/workouts/$id/sets/0/$index", ['status' => 'completed', 'reps' => 10, 'load' => 8, 'load_unit' => 'kg', 'client_request_id' => "timed-$index"]);
        $set(0)->assertCreated();
        $this->getJson("/api/v1/client/workouts/$id")->assertOk()->assertJsonPath('rest_target_seconds', 60)->assertJsonStructure(['rest_started_at', 'server_now']);
        $this->travel(20)->seconds();
        $timer = fn ($action) => $this->postJson("/api/v1/client/personal/workouts/$id/timer", ['action' => $action]);
        $timer('end_rest')->assertOk()->assertJsonPath('rest_seconds_total', 20);
        $timer('end_rest')->assertOk()->assertJsonPath('rest_seconds_total', 20);
        $this->travel(10)->seconds();
        $timer('pause')->assertOk();
        $set(1)->assertStatus(409);
        $this->travel(120)->seconds();
        $timer('resume')->assertOk()->assertJsonPath('paused_seconds', 120);
        $this->travel(30)->seconds();
        $set(1)->assertCreated();
        $this->postJson("/api/v1/client/workouts/$id/finish", ['action' => 'complete', 'energy_mode' => 'resistance'])->assertOk()
            ->assertJsonPath('session_seconds', 120)->assertJsonPath('rest_seconds_total', 20)->assertJsonPath('energy_kcal', 10)->assertJsonPath('status', 'completed');
        $this->getJson('/api/v1/client/progress')->assertOk()->assertJsonPath('session_stats.sets', 2)->assertJsonPath('session_stats.seconds', 120)
            ->assertJsonPath('session_stats.volume_kg', 160);
        $this->actingAs($this->client())->postJson("/api/v1/client/personal/workouts/$id/timer", ['action' => 'pause'])->assertNotFound();
    }

    public function test_personal_reminder_respects_time_and_is_sent_once(): void
    {
        $this->travelTo(Carbon::parse('2026-12-25 07:29:00', 'Asia/Kathmandu'));
        $u = $this->client();
        $id = $this->createSession($u);
        $this->postJson('/api/v1/client/personal/reminders', ['workout_reminders_enabled' => true, 'workout_reminder_time' => '07:30'])->assertOk();
        $this->assertSame(0, Reminders::workoutsToday());
        $this->travel(1)->minutes();
        $this->assertSame(1, Reminders::workoutsToday());
        $this->assertSame(0, Reminders::workoutsToday());
        $this->assertSame(1, Notice::where('user_id', $u->id)->where('title', 'like', "Today's workout:%")->count());
        $this->postJson('/api/v1/client/personal/reminders', ['workout_reminders_enabled' => false, 'workout_reminder_time' => '07:30'])->assertOk();
        $this->createSession($u);
        $this->assertSame(0, Reminders::workoutsToday());
    }

    public function test_activity_counts_more_than_sixty_meals_and_is_private(): void
    {
        $u = $this->client();
        $date = now('Asia/Kathmandu')->toDateString();
        for ($i = 0; $i < 70; $i++) {
            Meal::create(['client_id' => $u->client->id, 'meal_type' => 'snack', 'eaten_on' => $date, 'items' => []]);
        }
        $this->actingAs($u)->getJson('/api/v1/client/personal/activity')->assertOk()->assertJsonPath("activity.$date.food", 70);
        $this->actingAs($this->client())->getJson('/api/v1/client/personal/activity')->assertOk()->assertJsonMissingPath("activity.$date");
    }

    public function test_ai_meal_plan_is_paid_reviewable_and_not_logged_as_intake(): void
    {
        $u = $this->client();
        $date = now('Asia/Kathmandu')->toDateString();
        $foods = collect(range(1, 5))->map(fn ($i) => Food::create(['name' => "Test food $i", 'serving_label' => 'portion', 'status' => 'published', 'kcal' => 100]));
        $payload = ['start_date' => $date, 'days' => 1, 'food_ids' => $foods->pluck('id')->all()];
        config(['providers.ai.key' => 'test', 'providers.ai.model' => 'test']);
        Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(['days' => [['offset' => 0, 'breakfast' => [0, 1], 'lunch' => [2, 3], 'dinner' => [1, 4]]]])]]]])]);
        $this->actingAs($u)->postJson('/api/v1/client/smart-ai/meal-plan', $payload)->assertForbidden();
        Http::assertNothingSent();
        SmartAiSubscription::create(['client_id' => $u->client->id, 'amount_minor' => 100000, 'currency' => 'NPR', 'paid_on' => now(), 'proof_path' => 'fake', 'status' => 'active', 'starts_at' => now(), 'expires_at' => now()->addMonth()]);
        AiConsent::create(['client_id' => $u->client->id, 'purpose' => 'smart_ai', 'granted_at' => now()]);
        $result = $this->postJson('/api/v1/client/smart-ai/meal-plan', $payload)->assertCreated()->assertJsonCount(3, 'output.meals');
        $this->assertSame(0, PersonalMealPlan::count());
        $meals = $result->json('output.meals');
        $meals[0]['items'][0]['servings'] = 2;
        $id = $result->json('id');
        $this->postJson("/api/v1/client/smart-ai/meal-plan/$id/approve", ['meals' => $meals])->assertCreated()->assertJsonPath('0.items.0.kcal', 200);
        $this->postJson("/api/v1/client/smart-ai/meal-plan/$id/approve", ['meals' => $meals])->assertStatus(409);
        $this->assertSame(3,PersonalMealPlan::count());
        $this->assertSame(0,Meal::count());
        Http::assertSentCount(1);
    }
}
