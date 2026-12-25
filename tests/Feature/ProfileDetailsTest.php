<?php

namespace Tests\Feature;

use App\Models\ClientProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_details_skipped_at_signup_can_be_added_later_and_are_not_wiped_by_other_saves(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => 'client', 'status' => 'active'])->save();
        $profile = ClientProfile::create(['user_id' => $user->id, 'timezone' => 'Asia/Kathmandu']);
        $base = ['timezone' => 'Asia/Kathmandu', 'weight_unit' => 'kg'];

        $this->actingAs($user)->postJson('/api/v1/client/profile', $base + ['date_of_birth' => '2095-01-01'])->assertStatus(422);
        $this->actingAs($user)->postJson('/api/v1/client/profile', $base + ['date_of_birth' => '1995-04-12', 'gender' => 'female'])->assertOk();
        $this->actingAs($user)->postJson('/api/v1/client/profile', $base)->assertOk();

        $this->assertSame('1995-04-12', $profile->fresh()->date_of_birth->toDateString());
        $this->actingAs($user->fresh())->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('client.date_of_birth', '1995-04-12')->assertJsonPath('client.gender', 'female');

        $this->actingAs($user->fresh())->postJson('/api/v1/client/measurements', ['metric' => 'Waist', 'value' => 80, 'unit' => 'cm', 'measured_on' => now()->toDateString()])->assertCreated();
        $this->actingAs($user->fresh())->postJson('/api/v1/client/measurements', ['metric' => 'weight', 'value' => 73.2, 'unit' => 'kg', 'measured_on' => now()->toDateString()])
            ->assertCreated()->assertJsonPath('metric', 'Body weight');
        $missing = $this->actingAs($user->fresh())->getJson('/api/v1/client/today')->assertOk()->json('missing');
        $this->assertContains('height', $missing);
        $this->assertNotContains('waist', $missing);
        $this->assertNotContains('body weight', $missing);
        $this->assertNotContains('date of birth', $missing);
        $this->actingAs($user->fresh())->getJson('/api/v1/client/progress')->assertOk()
            ->assertJsonPath('measurements.0.metric', 'Body weight');
        $this->assertEquals(73.2, $this->actingAs($user->fresh())->getJson('/api/v1/client/progress')->json('measurements.0.value'));

        // A trainee with no trainer can keep private photos.
        \Illuminate\Support\Facades\Storage::fake('local');
        $photo = ['photo' => \Illuminate\Http\UploadedFile::fake()->image('a.jpg'), 'angle' => 'front', 'taken_on' => now()->toDateString()];
        $this->actingAs($user->fresh())->post('/api/v1/client/photos', $photo, ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('shared', false);
        $this->actingAs($user->fresh())->getJson('/api/v1/client/photos')->assertOk()->assertJsonCount(1, 'photos')->assertJsonPath('can_share', false);

        // A second photo for the same day replaces the first, file included.
        $first = \App\Models\ProgressPhoto::where('client_id', $profile->id)->first();
        $this->actingAs($user->fresh())->post('/api/v1/client/photos', ['photo' => \Illuminate\Http\UploadedFile::fake()->image('b.jpg')] + $photo, ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame(1, \App\Models\ProgressPhoto::where('client_id', $profile->id)->count());
        $this->assertNotSame($first->id, \App\Models\ProgressPhoto::where('client_id', $profile->id)->first()->id);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($first->path);
    }
}
