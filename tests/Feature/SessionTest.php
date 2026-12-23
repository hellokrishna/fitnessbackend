<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\ClientProfile;
use App\Models\Exercise;
use App\Models\PlatformPlan;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SessionTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private User $trainer;

    private User $client;

    private Relationship $rel;

    private Workout $workout;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-12-23 06:00:00', 'UTC'));

        $this->trainer = $this->user('trainer');
        $trainer = TrainerProfile::create(['user_id' => $this->trainer->id, 'display_name' => 'T', 'review_state' => 'approved', 'commercial_state' => 'active', 'timezone' => 'Asia/Kathmandu']);
        $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addYear(),
            'terms' => ['client_limit' => null, 'grace_days' => 0]]);

        $this->client = $this->user('client');
        $client = ClientProfile::create(['user_id' => $this->client->id]);
        $this->rel = Relationship::create(['trainer_id' => $trainer->id, 'client_id' => $client->id, 'status' => 'active', 'started_at' => now()->subDay()]);

        $program = Program::create(['trainer_id' => $trainer->id, 'name' => 'P', 'progression' => 'calendar', 'days' => []]);
        $assignment = Assignment::create(['relationship_id' => $this->rel->id, 'program_id' => $program->id, 'program_version' => 1, 'name' => 'P', 'progression' => 'calendar', 'start_date' => '2026-12-23']);
        $exercise = Exercise::first();
        $this->workout = Workout::create(['assignment_id' => $assignment->id, 'relationship_id' => $this->rel->id, 'client_id' => $client->id, 'sequence_index' => 0,
            'title' => 'Torso', 'scheduled_date' => '2026-12-23', 'exercises' => [['exercise_id' => $exercise->id, 'name' => $exercise->name, 'tracking_type' => 'strength', 'sets' => 2, 'rest_seconds' => 90]]]);
    }

    private function user(string $role): User
    {
        $user = new User(['name' => ucfirst($role), 'email' => uniqid().'@test.local', 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user->fresh());
    }

    public function test_session_start_and_set_times_are_recorded_and_visible_to_the_trainer(): void
    {
        $id = $this->workout->id;
        $started = $this->as($this->client)->postJson("/api/v1/client/workouts/$id/start")->assertOk()->json('started_at');
        $this->assertNotNull($started);

        Carbon::setTestNow(now()->addMinutes(5));
        $this->as($this->client)->postJson("/api/v1/client/workouts/$id/start")->assertOk()->assertJsonPath('started_at', $started);
        $this->as($this->client)->putJson("/api/v1/client/workouts/$id/sets/0/0", ['status' => 'completed', 'reps' => 8, 'client_request_id' => 'a', 'performed_at' => now()->addDay()->toIso8601String()])->assertSuccessful();
        // A device clock that runs ahead is pulled back to the server time.
        $this->assertSame(now()->toDateTimeString(), $this->workout->logs()->first()->performed_at->toDateTimeString());

        $log = $this->as($this->trainer)->getJson("/api/v1/trainer/clients/{$this->rel->id}/log")->assertOk();
        $this->assertSame(8, $log->json('workouts.0.logs.0.reps'));
        $this->assertNotNull($log->json('workouts.0.started_at'));

        $stranger = $this->user('client');
        ClientProfile::create(['user_id' => $stranger->id]);
        $this->as($stranger)->postJson("/api/v1/client/workouts/$id/start")->assertNotFound();
    }

    public function test_trainer_can_adjust_targets_but_not_below_logged_sets(): void
    {
        $id = $this->workout->id;
        $this->as($this->client)->putJson("/api/v1/client/workouts/$id/sets/0/1", ['status' => 'completed', 'reps' => 8, 'client_request_id' => 'a'])->assertSuccessful();

        $this->as($this->trainer)->postJson("/api/v1/trainer/workouts/$id", ['action' => 'targets', 'exercises' => [['sets' => 1, 'reps' => '10', 'load' => 20]]])->assertUnprocessable();
        $this->as($this->trainer)->postJson("/api/v1/trainer/workouts/$id", ['action' => 'targets', 'exercises' => [['sets' => 4, 'reps' => '10', 'load' => 22.5]]])->assertOk();

        $exercise = $this->workout->fresh()->exercises[0];
        $this->assertSame(4, $exercise['sets']);
        $this->assertSame('10', $exercise['reps']);
        $this->assertSame(22.5, $exercise['load']);
        $this->assertTrue($exercise['adjusted']);
        $this->assertSame(90, $exercise['rest_seconds']);
    }

    public function test_videos_and_messages_on_a_workout_are_private_to_the_two_people(): void
    {
        $id = $this->workout->id;
        $video = UploadedFile::fake()->create('squat.mp4', 2000, 'video/mp4');
        $post = $this->as($this->client)->post("/api/v1/workouts/$id/posts", ['media' => $video, 'exercise_index' => 0, 'body' => 'Check my form'], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('media_kind', 'video')->json('id');
        $this->as($this->trainer)->postJson("/api/v1/workouts/$id/posts", ['body' => 'Keep your chest up', 'exercise_index' => 0])->assertCreated();
        $this->as($this->trainer)->getJson("/api/v1/workouts/$id/posts")->assertOk()->assertJsonCount(2)->assertJsonMissingPath('0.path');
        $this->as($this->trainer)->get("/api/v1/workout-posts/$post/file")->assertOk();
        $this->as($this->trainer)->deleteJson("/api/v1/workout-posts/$post")->assertNotFound();

        $stranger = $this->user('client');
        ClientProfile::create(['user_id' => $stranger->id]);
        $this->as($stranger)->getJson("/api/v1/workouts/$id/posts")->assertNotFound();
        $this->as($stranger)->getJson("/api/v1/workout-posts/$post/file")->assertNotFound();

        $this->as($this->client)->postJson("/api/v1/workouts/$id/posts", [])->assertUnprocessable();
        $this->as($this->client)->deleteJson("/api/v1/workout-posts/$post")->assertNoContent();
    }
}
