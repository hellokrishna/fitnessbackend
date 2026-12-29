<?php

namespace Tests\Feature;

use App\Models\ClientProfile;
use App\Models\Exercise;
use App\Models\Machine;
use App\Models\PlatformPlan;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkoutBuilderTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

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

    public function test_guests_cannot_save_a_custom_machine(): void
    {
        $this->postJson('/api/v1/trainer/machines', ['name' => 'Hack squat'])->assertUnauthorized();
    }

    public function test_trainer_can_type_and_assign_a_workout_directly_from_a_client_profile(): void
    {
        $trainer = $this->trainer('DirectCoach');
        $rel = $this->client('DirectClient', $trainer);
        $other = $this->trainer('OtherCoach');
        $body = ['name' => 'Custom upper body', 'start_date' => now('Asia/Kathmandu')->toDateString(), 'weeks' => 2,
            'exercises' => [['custom_name' => 'Narrow grip row variation', 'tracking_type' => 'strength', 'equipment' => 'Cable',
                'sets' => 2, 'reps' => '10', 'load' => 15, 'rest_seconds' => 75, 'notes' => 'Slow movement',
                'set_targets' => [['reps' => '10', 'load' => 15], ['reps' => '8', 'load' => 20]]]]];

        $url = "/api/v1/trainer/clients/{$rel->id}/custom-workout";
        $this->actingAs($other->user)->postJson($url, $body)->assertNotFound();
        $this->assertSame(0, Program::where('trainer_id', $other->id)->count());
        $this->actingAs($trainer->user)->postJson($url, $body)->assertCreated()->assertJsonPath('name', 'Custom upper body');
        $workouts = Workout::where('relationship_id', $rel->id)->orderBy('scheduled_date')->get();
        $this->assertCount(2, $workouts);
        $this->assertSame('Narrow grip row variation', $workouts[0]->exercises[0]['name']);
        $this->assertSame(75, $workouts[0]->exercises[0]['rest_seconds']);
        $this->assertSame(20, $workouts[0]->exercises[0]['set_targets'][1]['load']);
        $this->assertSame($trainer->id, Exercise::where('name', 'Narrow grip row variation')->firstOrFail()->trainer_id);
    }

    public function test_clients_are_forbidden_from_saving_a_custom_machine(): void
    {
        $this->actingAs($this->user('Ram', 'client'));

        $this->postJson('/api/v1/trainer/machines', ['name' => 'Hack squat'])->assertForbidden();
    }

    public function test_trainer_can_build_a_plan_with_custom_machine_exercises_and_drop_sets(): void
    {
        $trainer = $this->trainer('Tara');
        $rel = $this->client('Ram', $trainer);
        $this->actingAs($trainer->user);

        $machine = $this->postJson('/api/v1/trainer/machines', ['name' => 'Hack squat sled'])
            ->assertCreated()->assertJsonPath('name', 'Hack squat sled')->json();
        $first = $this->postJson('/api/v1/trainer/exercises', [
            'name' => 'Close stance hack squat', 'category' => 'strength', 'tracking_type' => 'strength',
            'muscle_group' => 'Legs', 'equipment' => 'Hack squat sled', 'machine_id' => $machine['id'],
        ])->assertOk()->json();
        $second = $this->postJson('/api/v1/trainer/exercises', [
            'name' => 'Wide stance hack squat', 'category' => 'strength', 'tracking_type' => 'strength',
            'muscle_group' => 'Legs', 'equipment' => 'Hack squat sled', 'machine_id' => $machine['id'],
        ])->assertOk()->json();

        $this->getJson('/api/v1/trainer/machines')->assertOk()->assertJsonFragment(['name' => 'Hack squat sled']);

        $program = $this->postJson('/api/v1/trainer/builder/programs', [
            'name' => 'Machine legs', 'progression' => 'calendar',
            'days' => [[
                'title' => 'Legs', 'day_offset' => 0,
                'exercises' => [
                    [
                        'exercise_id' => $first['id'], 'machine_id' => $machine['id'], 'sets' => 3, 'reps' => '10', 'load' => 40, 'load_unit' => 'kg',
                        'set_targets' => [
                            ['reps' => '10', 'load' => 40],
                            ['reps' => '10', 'load' => 40],
                            ['reps' => '12', 'load' => 30],
                        ],
                    ],
                    ['exercise_id' => $second['id'], 'machine_id' => $machine['id'], 'sets' => 3, 'reps' => '12', 'load' => 30, 'load_unit' => 'kg'],
                ],
            ]],
        ])->assertSuccessful()
            ->assertJsonPath('days.0.exercises.0.equipment', 'Hack squat sled')
            ->assertJsonPath('days.0.exercises.0.set_targets.2.load', 30)
            ->assertJsonPath('days.0.exercises.1.name', 'Wide stance hack squat')
            ->json();

        $this->assertSame(2, count($program['days'][0]['exercises']));
        $this->assertTrue(Machine::find($machine['id'])->exercises()->where('exercises.id', $first['id'])->exists());

        $this->postJson("/api/v1/trainer/programs/{$program['id']}/assign", [
            'relationship_id' => $rel->id, 'start_date' => now()->toDateString(),
        ])->assertSuccessful();

        $workout = Workout::first();
        $this->assertSame(30, $workout->exercises[0]['set_targets'][2]['load']);
        $this->assertSame('Hack squat sled', $workout->exercises[1]['equipment']);
    }

    public function test_another_trainer_cannot_use_a_private_machine(): void
    {
        $owner = $this->trainer('Tara');
        $other = $this->trainer('Nima');
        $this->actingAs($owner->user);
        $machine = $this->postJson('/api/v1/trainer/machines', ['name' => 'Private sled'])->assertCreated()->json();

        $this->actingAs($other->user);
        $this->getJson('/api/v1/trainer/machines')->assertOk()->assertJsonMissing(['id' => $machine['id']]);
        $bench = Exercise::where('name', 'Bench press')->first();
        $this->postJson('/api/v1/trainer/builder/programs', [
            'name' => 'Stolen', 'progression' => 'calendar',
            'days' => [['title' => 'Day 1', 'day_offset' => 0, 'exercises' => [
                ['exercise_id' => $bench->id, 'machine_id' => $machine['id'], 'sets' => 3, 'reps' => '8'],
            ]]],
        ])->assertStatus(422);
        $this->assertSame(0, Program::where('trainer_id', $other->id)->count());
    }

    public function test_ready_made_machine_plan_can_be_copied_and_edited(): void
    {
        $trainer = $this->trainer('Tara');
        $this->actingAs($trainer->user);

        $keys = collect($this->getJson('/api/v1/trainer/starters')->assertOk()->json('workouts'))->pluck('key');
        $this->assertTrue($keys->contains('machine-gym'));
        $this->assertTrue($keys->contains('home'));
        $this->assertTrue($keys->contains('upper-lower'));

        $program = $this->postJson('/api/v1/trainer/starters/workout/machine-gym')->assertSuccessful()->json();
        $this->assertSame('Machine gym circuit', $program['name']);
        $this->assertGreaterThan(1, count($program['days'][0]['exercises']));

        $days = $program['days'];
        $days[0]['exercises'][0]['sets'] = 4;
        $days[0]['exercises'][0]['load'] = 50;
        $this->postJson('/api/v1/trainer/builder/programs/'.$program['id'], [
            'name' => $program['name'], 'description' => $program['description'], 'progression' => $program['progression'], 'days' => $days,
        ])->assertSuccessful()->assertJsonPath('days.0.exercises.0.sets', 4)->assertJsonPath('days.0.exercises.0.load', 50);
    }

    public function test_program_save_rejects_more_than_twelve_set_targets(): void
    {
        $trainer = $this->trainer('Tara');
        $this->actingAs($trainer->user);
        $bench = Exercise::where('name', 'Bench press')->first();

        $this->postJson('/api/v1/trainer/builder/programs', [
            'name' => 'Too many', 'progression' => 'calendar',
            'days' => [['title' => 'Day 1', 'day_offset' => 0, 'exercises' => [[
                'exercise_id' => $bench->id, 'sets' => 3, 'reps' => '8',
                'set_targets' => array_fill(0, 13, ['reps' => '8', 'load' => 20]),
            ]]]],
        ])->assertStatus(422);
        $this->assertSame(0, Program::count());
    }
}
