<?php

namespace Tests\Feature;

use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\PlatformPlan;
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

    public function test_photos_are_private_to_strangers(): void
    {
        Storage::fake('local');
        [$owner] = $this->trainer(false);
        $this->actingAs($owner)->post('/api/v1/account/photo', ['photo' => UploadedFile::fake()->image('me.png', 100, 100)])->assertOk();

        $this->get("/api/v1/photos/{$owner->id}")->assertOk();
        [$stranger] = $this->trainer(false);
        $this->actingAs($stranger)->getJson("/api/v1/photos/{$owner->id}")->assertNotFound();
    }
}
