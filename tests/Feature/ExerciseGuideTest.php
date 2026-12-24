<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\ClientInvoice;
use App\Models\ClientPackage;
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
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExerciseGuideTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_a_guide_reaches_only_the_trainers_own_trainees(): void
    {
        Storage::fake('local');
        [$trainer, $profile] = $this->trainer();
        [$otherTrainer] = $this->trainer();
        $client = $this->user('client');
        $clientProfile = ClientProfile::create(['user_id' => $client->id]);
        $rel = Relationship::create(['trainer_id' => $profile->id, 'client_id' => $clientProfile->id, 'status' => 'active', 'started_at' => now()]);
        $exercise = Exercise::first();
        $program = Program::create(['trainer_id' => $profile->id, 'name' => 'P', 'progression' => 'calendar', 'days' => []]);
        $assignment = Assignment::create(['relationship_id' => $rel->id, 'program_id' => $program->id, 'program_version' => 1, 'name' => 'P', 'progression' => 'calendar', 'start_date' => now()->toDateString()]);
        $workout = Workout::create(['assignment_id' => $assignment->id, 'relationship_id' => $rel->id, 'client_id' => $clientProfile->id, 'sequence_index' => 0,
            'title' => 'Legs', 'scheduled_date' => now()->toDateString(), 'exercises' => [['exercise_id' => $exercise->id, 'name' => $exercise->name, 'tracking_type' => 'strength', 'sets' => 2]]]);

        $this->as($trainer)->postJson("/api/v1/trainer/guides/{$exercise->id}", [])->assertUnprocessable();
        $id = $this->as($trainer)->post("/api/v1/trainer/guides/{$exercise->id}", [
            'video' => UploadedFile::fake()->create('squat.mp4', 2000, 'video/mp4'), 'mistakes' => "Do not bounce\nDo not round your back",
        ], ['Accept' => 'application/json'])->assertSuccessful()->assertJsonPath('has_video', true)->assertJsonMissingPath('video_path')->json('id');

        // Editing the text keeps the video.
        $this->as($trainer)->postJson("/api/v1/trainer/guides/{$exercise->id}", ['form_tips' => 'Chest up'])->assertOk()->assertJsonPath('has_video', true);

        // Not paid yet: nothing is shown or playable.
        $this->as($client)->getJson("/api/v1/client/workouts/{$workout->id}")->assertOk()->assertJsonPath('guides_locked', true)->assertJsonMissingPath("guides.{$exercise->id}");
        $this->as($client)->getJson('/api/v1/client/videos')->assertOk()->assertJsonPath('locked', true)->assertJsonCount(0, 'guides');
        $this->as($client)->getJson("/api/v1/guides/$id/video")->assertNotFound();

        $invoice = ClientInvoice::create(['relationship_id' => $rel->id, 'number' => 'INV-1', 'currency' => 'NPR', 'amount_minor' => 1000, 'terms' => []]);
        ClientPackage::create(['relationship_id' => $rel->id, 'invoice_id' => $invoice->id, 'name' => 'Month', 'starts_at' => now(), 'expires_at' => now()->addMonth()]);

        $this->as($client)->getJson("/api/v1/client/workouts/{$workout->id}")->assertOk()->assertJsonPath("guides.{$exercise->id}.form_tips", 'Chest up');
        $this->as($client)->getJson('/api/v1/client/videos')->assertOk()->assertJsonPath('guides.0.exercise.name', $exercise->name);

        // The trainer can log sets and finish for the trainee; another trainer cannot.
        $set = "/api/v1/trainer/workouts/{$workout->id}/sets/0/0";
        $body = ['status' => 'completed', 'reps' => 8, 'client_request_id' => 'a'];
        $this->as($otherTrainer)->putJson($set, $body)->assertNotFound();
        $this->as($trainer)->putJson($set, $body)->assertSuccessful();
        $this->as($trainer)->postJson("/api/v1/trainer/workouts/{$workout->id}/finish", ['action' => 'complete'])->assertOk()->assertJsonPath('status', 'partial');
        $this->as($client)->getJson("/api/v1/client/workouts/{$workout->id}")->assertOk()->assertJsonPath('logs.0.reps', 8);
        $this->as($client)->get("/api/v1/guides/$id/video")->assertOk();
        $this->as($otherTrainer)->getJson("/api/v1/guides/$id/video")->assertNotFound();
        $this->as($otherTrainer)->deleteJson("/api/v1/trainer/guides/$id")->assertNotFound();

        $rel->update(['status' => 'ended']);
        $this->as($client)->getJson("/api/v1/guides/$id/video")->assertNotFound();

        $this->as($trainer)->deleteJson("/api/v1/trainer/guides/$id")->assertNoContent();
        $this->assertEmpty(Storage::disk('local')->allFiles('guides'));
    }

    public function test_a_phone_video_saved_as_mov_is_accepted(): void
    {
        Storage::fake('local');
        [$trainer] = $this->trainer();
        $exercise = Exercise::first();

        $this->as($trainer)->post("/api/v1/trainer/guides/{$exercise->id}", [
            'video' => UploadedFile::fake()->create('squat.mov', 800, 'video/quicktime'),
        ], ['Accept' => 'application/json'])->assertSuccessful()->assertJsonPath('has_video', true);
    }

    /** @return array{User, TrainerProfile} */
    private function trainer(): array
    {
        $user = $this->user('trainer');
        $profile = TrainerProfile::create(['user_id' => $user->id, 'display_name' => 'T', 'review_state' => 'approved', 'commercial_state' => 'active', 'timezone' => 'Asia/Kathmandu']);
        $plan = PlatformPlan::create(['name' => 'Test'.uniqid(), 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        TrainerSubscription::create(['trainer_id' => $profile->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addYear(),
            'terms' => ['client_limit' => null, 'grace_days' => 0]]);

        return [$user, $profile];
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
}
