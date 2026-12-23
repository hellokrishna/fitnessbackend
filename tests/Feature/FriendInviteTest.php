<?php

namespace Tests\Feature;

use App\Models\ClientProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FriendInviteTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_trainee_without_a_trainer_can_email_friends_the_signup_link_within_limits(): void
    {
        config(['mail.default' => 'array']);
        $user = User::factory()->create();
        $user->forceFill(['role' => 'client', 'status' => 'active', 'email_verified_at' => now()])->save();
        ClientProfile::create(['user_id' => $user->id, 'timezone' => 'Asia/Kathmandu']);
        $send = fn (array $body) => $this->actingAs($user->fresh())->postJson('/api/v1/client/referral/email', $body);

        $this->actingAs($user)->getJson('/api/v1/client/referral')->assertOk()->assertJsonPath('trainer_name', null)
            ->assertJsonPath('url', config('nexis.frontend_url').'/signup?role=client');

        $send(['emails' => ['not-an-email']])->assertStatus(422);
        $send(['emails' => ['a@test.local'], 'message' => 'see http://bad.example'])->assertStatus(422);
        $send(['emails' => ['a@test.local', 'A@test.local', 'b@test.local']])->assertOk()->assertJsonCount(2, 'sent');

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('/signup?role=client', $messages[0]->getOriginalMessage()->getTextBody());

        $user->forceFill(['email_verified_at' => null])->save();
        $send(['emails' => ['c@test.local']])->assertForbidden();
    }
}
