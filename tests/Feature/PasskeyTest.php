<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasskeyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Referer', config('nexis.frontend_url')); // gives API requests a session, as in the browser
    }

    private function user(string $role = 'client'): User
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'Asha', 'email' => "$role@example.com", 'password' => 'password-1234',
            'password_confirmation' => 'password-1234', 'role' => $role, 'accept_terms' => true])->assertCreated();

        return User::where('email', "$role@example.com")->firstOrFail();
    }

    private function passkeyFor(User $user)
    {
        return $user->passkeys()->create(['name' => 'Phone', 'credential_id' => "id-{$user->id}", 'credential' => []]);
    }

    public function test_adding_a_passkey_needs_the_password_and_uses_the_frontend_address(): void
    {
        $this->actingAs($this->user('trainer'));

        $this->postJson('/api/v1/account/passkeys/options', ['password' => 'wrong-password'])->assertUnprocessable();
        $this->postJson('/api/v1/account/passkeys/options', ['password' => 'password-1234'])->assertOk()
            ->assertJsonPath('options.rp.id', parse_url(config('nexis.frontend_url'), PHP_URL_HOST))
            ->assertJsonPath('options.authenticatorSelection.userVerification', 'required');
    }

    public function test_only_the_owner_can_remove_a_passkey(): void
    {
        $owner = $this->user();
        $passkey = $this->passkeyFor($owner);
        $other = $this->user('trainer');

        $this->actingAs($other)->deleteJson("/api/v1/account/passkeys/{$passkey->id}")->assertNotFound();
        $this->actingAs($owner)->deleteJson("/api/v1/account/passkeys/{$passkey->id}")->assertNoContent();
        $this->assertSame(0, $owner->passkeys()->count());
    }

    public function test_reset_link_is_emailed_to_both_roles_and_a_reset_removes_passkeys(): void
    {
        foreach (['client', 'trainer'] as $role) {
            $user = $this->user($role);
            $this->passkeyFor($user);
            Notification::fake();

            $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])->assertOk();
            Notification::assertSentTo($user, ResetPassword::class, function ($n) use ($user, $role) {
                $mail = $n->toMail($user);

                return str_contains(implode(' ', $mail->introLines), $role === 'trainer' ? 'trainer' : 'trainee')
                    && str_contains($mail->actionUrl, '/recover?token=');
            });

            $this->postJson('/api/v1/auth/password/reset', ['token' => Password::createToken($user), 'email' => $user->email,
                'password' => 'new-password-1234', 'password_confirmation' => 'new-password-1234'])->assertOk();
            $this->assertSame(0, $user->passkeys()->count());
        }
    }
}
