<?php

namespace Tests\Feature;

use App\Domain\Billing;
use App\Models\ClientInvoice;
use App\Models\ClientProfile;
use App\Models\MealTemplate;
use App\Models\MealTemplateAssignment;
use App\Models\Package;
use App\Models\PaymentProof;
use App\Models\PlatformPlan;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class OnlinePlanTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function user(string $name, string $role): User
    {
        $user = new User(['name' => $name, 'email' => strtolower($name).'@online.local', 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    public function test_the_trainer_sets_workouts_and_meals_day_by_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 06:00:00', 'UTC'));
        $coach = $this->user('Tara', 'trainer');
        $trainer = TrainerProfile::create(['user_id' => $coach->id, 'display_name' => 'Tara', 'review_state' => 'approved', 'commercial_state' => 'active', 'timezone' => 'Asia/Kathmandu']);
        $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addYear(),
            'terms' => ['client_limit' => null, 'grace_days' => 0]]);
        $ram = $this->user('Ram', 'client');
        $client = ClientProfile::create(['user_id' => $ram->id, 'timezone' => 'Asia/Kathmandu']);
        $rel = Relationship::create(['trainer_id' => $trainer->id, 'client_id' => $client->id, 'status' => 'active', 'started_at' => now()]);
        $exercise = \App\Models\Exercise::whereNull('trainer_id')->whereNotNull('muscle_group')->firstOrFail();

        $program = $this->actingAs($coach->fresh())->postJson('/api/v1/trainer/builder/programs', ['name' => 'Month', 'progression' => 'calendar', 'days' => [
            ['title' => 'Day 1', 'day_offset' => 0, 'exercises' => [['exercise_id' => $exercise->id, 'sets' => 4, 'reps' => '8-10', 'muscle' => 'Quads, glutes']],
                'meals' => [['meal' => 'breakfast', 'text' => '3 eggs and oats', 'kcal' => 450]]],
            ['title' => 'Rest', 'day_offset' => 1, 'exercises' => [], 'meals' => [['meal' => 'lunch', 'text' => 'Dal bhat']]],
        ]])->assertSuccessful()->json();
        $this->postJson('/api/v1/trainer/builder/programs', ['name' => 'Bad', 'progression' => 'calendar', 'days' => [['title' => 'Empty', 'day_offset' => 0, 'exercises' => []]]])->assertStatus(422);
        $this->postJson("/api/v1/trainer/programs/{$program['id']}/assign", ['relationship_id' => $rel->id, 'start_date' => '2026-12-23'])->assertSuccessful();

        $this->assertSame('Quads, glutes', Workout::sole()->exercises[0]['muscle']); // no workout for the rest day
        $this->app['auth']->forgetGuards();
        $this->actingAs($ram->fresh())->getJson('/api/v1/client/today')->assertOk()->assertJsonPath('meal_plan.0.text', '3 eggs and oats');
        Carbon::setTestNow(Carbon::parse('2026-12-24 06:00:00', 'UTC'));
        $this->getJson('/api/v1/client/today')->assertOk()->assertJsonPath('meal_plan.0.text', 'Dal bhat');
    }

    public function test_paying_for_a_package_assigns_its_plans_and_the_trainer_can_track_them(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 06:00:00', 'UTC'));
        $coach = $this->user('Tara', 'trainer');
        $trainer = TrainerProfile::create(['user_id' => $coach->id, 'display_name' => 'Tara', 'review_state' => 'approved', 'commercial_state' => 'active', 'timezone' => 'Asia/Kathmandu']);
        $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addYear(),
            'terms' => ['client_limit' => null, 'grace_days' => 0]]);
        $ram = $this->user('Ram', 'client');
        $client = ClientProfile::create(['user_id' => $ram->id, 'timezone' => 'Asia/Kathmandu']);
        $rel = Relationship::create(['trainer_id' => $trainer->id, 'client_id' => $client->id, 'status' => 'active', 'started_at' => now(), 'share_nutrition' => true]);

        $program = Program::create(['trainer_id' => $trainer->id, 'name' => 'Online strength', 'progression' => 'calendar',
            'days' => [['title' => 'Legs', 'day_offset' => 0, 'exercises' => [['name' => 'Squat', 'sets' => 3]]]]]);
        $diet = MealTemplate::create(['trainer_id' => $trainer->id, 'name' => 'Lean diet', 'sections' => [['title' => 'Breakfast', 'guidance' => 'Eggs', 'food_ids' => [], 'foods' => []]]]);
        $this->actingAs($coach->fresh())->postJson('/api/v1/trainer/packages', ['name' => 'Online', 'price_minor' => 5000, 'session_count' => 0,
            'validity_days' => 30, 'program_id' => $program->id, 'meal_template_id' => $diet->id])->assertSuccessful();

        $this->app['auth']->forgetGuards();
        $this->actingAs($ram->fresh())->postJson('/api/v1/client/packages/'.Package::sole()->id)->assertSuccessful();
        $invoice = ClientInvoice::sole();
        $proof = PaymentProof::create(['invoice_id' => $invoice->id, 'amount_minor' => 5000, 'paid_on' => '2026-12-23', 'proof_path' => 'x']);
        Billing::verifyClientPayment($proof, 5000, $coach);

        $this->assertSame('Legs', Workout::sole()->title);
        $this->assertSame('Lean diet', MealTemplateAssignment::sole()->snapshot['name']);

        $this->app['auth']->forgetGuards();
        $this->actingAs($coach->fresh())->getJson('/api/v1/trainer/tracking')->assertOk()
            ->assertJsonPath('0.name', 'Ram')->assertJsonPath('0.planned', 1)->assertJsonPath('0.done', 0)->assertJsonPath('0.meal_days', 0);
    }
}
