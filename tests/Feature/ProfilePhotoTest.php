<?php

namespace Tests\Feature;

use App\Models\ClientProfile;
use App\Models\PlatformPlan;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfilePhotoTest extends TestCase
{
    use RefreshDatabase;

    private function trainer(bool $listed): array
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => 'trainer'])->save();
        $trainer = TrainerProfile::create(['user_id' => $user->id, 'display_name' => 'Coach', 'review_state' => 'approved', 'listed' => $listed]);
        $plan = PlatformPlan::create(['name' => 'P', 'billing_interval' => 'monthly', 'price_minor' => 1, 'onboarding_fee_minor' => 0, 'commission_bps' => 0]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active',
            'starts_at' => now(), 'ends_at' => now()->addMonth(), 'terms' => []]);

        return [$user, $trainer];
    }

    public function test_only_trainers_who_opted_in_are_public(): void
    {
        Storage::fake('local');
        [$shown, $listed] = $this->trainer(true);
        [, $hidden] = $this->trainer(false);

        $this->actingAs($shown)->post('/api/v1/account/photo', ['photo' => UploadedFile::fake()->image('me.jpg', 2000, 3000)])->assertOk();
        $this->assertSame(1200, getimagesize(Storage::disk('local')->path($shown->fresh()->photo_path))[1]);

        $this->app['auth']->forgetGuards();
        $list = $this->getJson('/api/v1/public/trainers')->assertOk()->json();
        $this->assertSame([$listed->id], array_column($list, 'id'));
        $this->assertArrayNotHasKey('user', $list[0]);
        $this->get($list[0]['photo_url'])->assertOk();
        $this->getJson("/api/v1/public/trainers/{$hidden->id}/photo")->assertNotFound();
        $this->getJson("/api/v1/public/trainers/{$listed->id}")->assertOk()->assertJsonPath('display_name', 'Coach')->assertJsonMissingPath('user');
        $this->getJson("/api/v1/public/trainers/{$hidden->id}")->assertNotFound();
    }

    public function test_approving_a_trainer_shows_them_on_the_website(): void
    {
        [$user, $trainer] = $this->trainer(false);
        $trainer->update(['review_state' => 'submitted', 'listed' => false]);
        $admin = User::factory()->make();
        $admin->role = 'super_admin';
        $admin->status = 'active';
        $admin->save();

        $this->actingAs($admin)->postJson("/api/v1/admin/trainers/{$trainer->id}/review", ['decision' => 'approved'])->assertOk();
        $this->assertTrue((bool) $trainer->fresh()->listed);
        $this->app['auth']->forgetGuards();
        $this->assertSame([$trainer->id], array_column($this->getJson('/api/v1/public/trainers')->assertOk()->json(), 'id'));
        $this->getJson("/api/v1/public/trainers/{$trainer->id}")->assertOk()->assertJsonPath('display_name', 'Coach');

        $this->actingAs($user->fresh())->postJson('/api/v1/trainer/profile', [
            'display_name' => 'Coach', 'timezone' => 'Asia/Kathmandu', 'listed' => false,
        ])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->assertSame([], $this->getJson('/api/v1/public/trainers')->assertOk()->json());
    }

    public function test_photos_are_private_to_strangers(): void
    {
        Storage::fake('local');
        [$owner] = $this->trainer(false);
        $this->actingAs($owner)->post('/api/v1/account/photo', ['photo' => UploadedFile::fake()->image('me.png', 100, 100)])->assertOk();

        $this->get("/api/v1/photos/{$owner->id}")->assertOk();
        [$stranger] = $this->trainer(false);
        $this->actingAs($stranger)->getJson("/api/v1/photos/{$owner->id}")->assertNotFound();
    }

    public function test_connected_trainer_and_trainee_see_each_others_profile_photos(): void
    {
        Storage::fake('local');
        [$trainerUser, $trainer] = $this->trainer(false);
        $trainee = User::factory()->create();
        $trainee->forceFill(['role' => 'client', 'status' => 'active'])->save();
        $client = ClientProfile::create(['user_id' => $trainee->id, 'timezone' => 'Asia/Kathmandu']);
        $relationship = Relationship::create([
            'trainer_id' => $trainer->id, 'client_id' => $client->id, 'status' => 'active', 'started_at' => now(),
        ]);

        $this->actingAs($trainerUser)->post('/api/v1/account/photo', ['photo' => UploadedFile::fake()->image('coach.jpg', 120, 120)])->assertOk();
        $this->actingAs($trainee)->post('/api/v1/account/photo', ['photo' => UploadedFile::fake()->image('trainee.jpg', 120, 120)])->assertOk();

        $traineePhoto = $trainee->fresh()->photoUrl();
        $trainerPhoto = $trainerUser->fresh()->photoUrl();

        $this->actingAs($trainerUser->fresh())->getJson('/api/v1/trainer/clients')->assertOk()
            ->assertJsonPath('data.0.id', $relationship->id)
            ->assertJsonPath('data.0.photo_url', $traineePhoto);
        $this->actingAs($trainerUser->fresh())->getJson('/api/v1/trainer/tracking')->assertOk()
            ->assertJsonPath('0.photo_url', $traineePhoto);
        $this->actingAs($trainerUser->fresh())->get($traineePhoto)->assertOk();

        $this->actingAs($trainee->fresh())->getJson('/api/v1/client/connections')->assertOk()
            ->assertJsonPath('0.trainer.photo_url', $trainerPhoto);
        $this->actingAs($trainee->fresh())->getJson('/api/v1/threads')->assertOk()
            ->assertJsonPath('0.photo_url', $trainerPhoto);
        $this->actingAs($trainee->fresh())->get($trainerPhoto)->assertOk();

        [$stranger] = $this->trainer(false);
        $this->actingAs($stranger)->getJson("/api/v1/photos/{$trainee->id}")->assertNotFound();
    }

    public function test_invite_preview_shows_the_trainer_photo_before_connecting(): void
    {
        Storage::fake('local');
        [$trainerUser] = $this->trainer(false);
        $this->actingAs($trainerUser)->post('/api/v1/account/photo', ['photo' => UploadedFile::fake()->image('coach.jpg', 120, 120)])->assertOk();
        $url = $this->actingAs($trainerUser->fresh())->postJson('/api/v1/trainer/invitations', [])->assertOk()->json('url');
        $token = basename(parse_url($url, PHP_URL_PATH));

        $this->app['auth']->forgetGuards();
        $preview = $this->getJson("/api/v1/invitations/{$token}/preview")->assertOk()->json();
        $this->assertNotEmpty($preview['photo_url']);
        $this->get($preview['photo_url'])->assertOk();
        $this->getJson('/api/v1/invitations/not-a-real-token/photo')->assertNotFound();
    }
}
