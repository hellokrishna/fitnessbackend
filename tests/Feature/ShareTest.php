<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\ClientProfile;
use App\Models\MealTemplate;
use App\Models\MealTemplateAssignment;
use App\Models\PlatformPlan;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShareTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, string $role): User
    {
        $user = new User(['name' => $name, 'email' => strtolower($name).'@test.local', 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function trainer(string $name): TrainerProfile
    {
        $trainer = TrainerProfile::create(['user_id' => $this->user($name, 'trainer')->id, 'display_name' => $name, 'timezone' => 'Asia/Kathmandu',
            'review_state' => 'approved', 'commercial_state' => 'active']);
        $plan = PlatformPlan::create(['name' => "Plan $name", 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addYear(), 'terms' => ['client_limit' => null, 'grace_days' => 0]]);

        return $trainer;
    }

    private function client(string $name, TrainerProfile $trainer): Relationship
    {
        $client = ClientProfile::create(['user_id' => $this->user($name, 'client')->id, 'timezone' => 'Asia/Kathmandu']);

        return Relationship::create(['trainer_id' => $trainer->id, 'client_id' => $client->id, 'status' => 'active', 'started_at' => now()]);
    }

    public function test_ready_made_plans_go_to_several_clients_at_once(): void
    {
        $this->seed();
        $trainer = $this->trainer('Tara');
        $ram = $this->client('Ram', $trainer);
        $sita = $this->client('Sita', $trainer);
        $stranger = $this->client('Hari', $this->trainer('Other'));
        $body = ['starter_workout' => 'full-body', 'starter_diet' => 'balanced', 'start_date' => now()->toDateString()];
        $this->actingAs($trainer->user);

        // One client of another trainer stops the whole request.
        $this->postJson('/api/v1/trainer/share', $body + ['relationship_ids' => [$ram->id, $stranger->id]])->assertStatus(404);
        $this->assertSame(0, Assignment::count());

        $this->postJson('/api/v1/trainer/share', $body + ['relationship_ids' => [$ram->id, $sita->id]])->assertOk()->assertJson(['clients' => 2]);
        $this->postJson('/api/v1/trainer/share', $body + ['relationship_ids' => [$ram->id]])->assertOk();

        $this->assertSame([1, 1], [Program::count(), MealTemplate::count()]); // the copy is reused
        $this->assertSame(2, Assignment::count());
        $this->assertSame(24, Workout::count()); // 3 a week for 4 weeks, each
        $this->assertSame(2, MealTemplateAssignment::count());
        $row = collect($this->getJson('/api/v1/trainer/tracking')->assertOk()->json())->firstWhere('name', 'Ram');
        $this->assertSame(['Full body, 3 days a week'], $row['programs']);
        $this->assertSame(['Balanced eating'], $row['diets']);
    }

    public function test_a_trainer_can_preview_ready_made_meals_and_sessions_before_copying(): void
    {
        $trainer = $this->trainer('Tara');
        $this->actingAs($trainer->user);

        $starters = $this->getJson('/api/v1/trainer/starters')->assertOk()->json();
        $diet = collect($starters['diets'])->firstWhere('key', 'balanced');
        $workout = collect($starters['workouts'])->firstWhere('key', 'full-body');

        $this->assertSame('Balanced eating', $diet['name']);
        $this->assertSame('Breakfast', $diet['sections'][0]['title']);
        $this->assertSame('A protein food, a whole grain and a fruit.', $diet['sections'][0]['guidance']);
        $this->assertCount(4, $diet['sections']);
        $this->assertSame('Full body, 3 days a week', $workout['name']);
        $this->assertSame('Full body A', $workout['sessions'][0]['title']);
        $this->assertSame('Goblet squat', $workout['sessions'][0]['exercises'][0]['name']);
        $this->assertSame(0, MealTemplate::count());
        $this->assertSame(0, Program::count());
    }

    public function test_a_trainer_can_copy_a_ready_made_plan_to_edit(): void
    {
        $this->seed();
        $trainer = $this->trainer('Tara');
        $this->actingAs($trainer->user);

        $workout = $this->postJson('/api/v1/trainer/starters/workout/full-body')->assertSuccessful()->json();
        $this->assertSame('Full body, 3 days a week', $workout['name']);
        $this->assertNotEmpty($workout['days']);
        $this->assertSame(10, $workout['days'][0]['exercises'][0]['load']);
        $this->assertSame('10-12', $workout['days'][0]['exercises'][0]['reps']);
        $again = $this->postJson('/api/v1/trainer/starters/workout/full-body')->assertSuccessful()->json();
        $this->assertSame($workout['id'], $again['id']);

        $diet = $this->postJson('/api/v1/trainer/starters/diet/balanced')->assertSuccessful()->json();
        $this->assertSame('Balanced eating', $diet['name']);
        $this->assertCount(4, $diet['sections']);
        $this->postJson('/api/v1/trainer/starters/diet/balanced')->assertSuccessful()->assertJsonPath('id', $diet['id']);

        $this->assertSame(1, Program::count());
        $this->assertSame(1, MealTemplate::count());
        $this->postJson('/api/v1/trainer/starters/workout/unknown')->assertStatus(422);
        $this->postJson('/api/v1/trainer/starters/other/full-body')->assertNotFound();
    }

    public function test_a_trainer_can_set_reps_and_weights_for_one_trainee(): void
    {
        $this->seed();
        $trainer = $this->trainer('Tara');
        $ram = $this->client('Ram', $trainer);
        $this->actingAs($trainer->user);
        $program = $this->postJson('/api/v1/trainer/starters/workout/full-body')->assertSuccessful()->json();
        $days = collect($program['days'])->map(fn ($day) => [
            'day_offset' => $day['day_offset'],
            'exercises' => collect($day['exercises'])->map(fn ($e) => [
                'sets' => $e['sets'], 'reps' => $e['reps'] ?? null, 'load' => ($e['name'] ?? '') === 'Goblet squat' ? 16 : ($e['load'] ?? null),
            ])->all(),
        ])->all();

        $this->postJson("/api/v1/trainer/programs/{$program['id']}/assign", [
            'relationship_id' => $ram->id, 'start_date' => now()->toDateString(), 'days' => $days,
        ])->assertSuccessful();

        $workout = Workout::where('client_id', $ram->client_id)->orderBy('scheduled_date')->firstOrFail();
        $this->assertSame(16, collect($workout->exercises)->firstWhere('name', 'Goblet squat')['load']);
        $this->assertSame(10, Program::find($program['id'])->days[0]['exercises'][0]['load']);

        $days[0]['exercises'][0]['load'] = 18;
        $assignment = Assignment::where('relationship_id', $ram->id)->firstOrFail();
        $this->postJson("/api/v1/trainer/assignments/{$assignment->id}", ['action' => 'customize', 'days' => $days])->assertOk();
        $this->assertSame(18, collect($workout->fresh()->exercises)->firstWhere('name', 'Goblet squat')['load']);
    }
}
