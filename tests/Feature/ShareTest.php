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
}