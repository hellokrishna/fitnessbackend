<?php

namespace Tests\Feature;

use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NexisBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Referer', 'http://localhost:3000');
        config([
            'nexis.market_api' => 'https://backend.nexisnepal.com',
            'nexis.bridge_secret' => 'bridge-secret',
        ]);
    }

    public function test_nexis_handoff_creates_a_trainer_session_from_a_shop_code(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://backend.nexisnepal.com/api/v1/training/bridge/redeem' => Http::response([
                'email' => 'coach@nexis.test',
                'name' => 'Coach Nexis',
                'phone' => null,
                'password_hash' => Hash::make('market-password'),
                'email_verified' => true,
                'intent' => 'trainer',
                'next' => '/trainer/dashboard',
            ]),
        ]);

        $this->postJson('/api/v1/auth/nexis', ['code' => 'handoff-code'])
            ->assertOk()
            ->assertJsonPath('email', 'coach@nexis.test')
            ->assertJsonPath('role', 'trainer')
            ->assertJsonPath('next', '/trainer/dashboard');

        $this->assertDatabaseHas('users', ['email' => 'coach@nexis.test', 'role' => 'trainer']);
        $this->assertTrue(TrainerProfile::where('display_name', 'Coach Nexis')->exists());
        Http::assertSent(fn ($request) => $request->url() === 'https://backend.nexisnepal.com/api/v1/training/bridge/redeem'
            && $request->hasHeader('X-Nexis-Bridge', 'bridge-secret')
            && $request['code'] === 'handoff-code');
    }

    public function test_nexis_handoff_returns_422_when_the_shop_rejects_the_code(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://backend.nexisnepal.com/api/v1/training/bridge/redeem' => Http::response(['message' => 'This sign-in link has expired. Start again from Nexis Fitness.'], 422),
        ]);

        $this->postJson('/api/v1/auth/nexis', ['code' => 'stale-code'])->assertStatus(422);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_login_accepts_nexis_fitness_credentials_when_the_portal_account_is_missing(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://backend.nexisnepal.com/api/v1/training/bridge/login' => Http::response([
                'email' => 'client@nexis.test',
                'name' => 'Client Nexis',
                'phone' => null,
                'password_hash' => Hash::make('market-password'),
                'email_verified' => true,
            ]),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'client@nexis.test',
            'password' => 'market-password',
        ])
            ->assertOk()
            ->assertJsonPath('email', 'client@nexis.test')
            ->assertJsonPath('role', 'client');

        $user = User::where('email', 'client@nexis.test')->first();
        $this->assertNotNull($user);
        $this->assertTrue(Hash::check('market-password', $user->password));
        Http::assertSent(fn ($request) => $request->url() === 'https://backend.nexisnepal.com/api/v1/training/bridge/login'
            && $request['email'] === 'client@nexis.test');
    }

    public function test_login_returns_422_when_neither_portal_nor_shop_accepts_the_password(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://backend.nexisnepal.com/api/v1/training/bridge/login' => Http::response(['message' => 'These credentials do not match a Nexis Fitness account.'], 422),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'missing@nexis.test',
            'password' => 'wrong-password',
        ])->assertStatus(422);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_super_admin_cannot_enter_through_the_shop_handoff(): void
    {
        $admin = new User(['name' => 'Admin', 'email' => 'admin@nexis.test', 'password' => 'long-password-123']);
        $admin->role = 'super_admin';
        $admin->email_verified_at = now();
        $admin->save();

        Http::preventStrayRequests();
        Http::fake([
            'https://backend.nexisnepal.com/api/v1/training/bridge/redeem' => Http::response([
                'email' => 'admin@nexis.test',
                'name' => 'Admin',
                'password_hash' => Hash::make('market-password'),
                'email_verified' => true,
                'intent' => 'trainer',
            ]),
        ]);

        $this->postJson('/api/v1/auth/nexis', ['code' => 'handoff-code'])->assertForbidden();
        $this->assertGuest();
    }
}
