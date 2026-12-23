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
    }
}
