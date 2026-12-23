<?php

namespace Tests\Feature;

use App\Models\ClientInvoice;
use App\Models\ClientProfile;
use App\Models\Invitation;
use App\Models\Package;
use App\Models\PlatformPlan;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GrowthTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, string $role): User
    {
        $user = new User(['name' => $name, 'email' => strtolower($name).'@test.local', 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user->refresh();
    }

    private function trainer(): TrainerProfile
    {
        $trainer = TrainerProfile::create(['user_id' => $this->user('Tara', 'trainer')->id, 'display_name' => 'Tara', 'timezone' => 'Asia/Kathmandu',
            'review_state' => 'approved', 'commercial_state' => 'active']);
        $plan = PlatformPlan::create(['name' => 'Plan', 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addYear(), 'terms' => ['client_limit' => null, 'grace_days' => 0]]);

        return $trainer;
    }

    private function client(string $name): User
    {
        $user = $this->user($name, 'client');
        ClientProfile::create(['user_id' => $user->id, 'timezone' => 'Asia/Kathmandu']);

        return $user;
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    private function join(User $user, string $url): Relationship
    {
        $token = basename($url);
        $this->as($user)->postJson("/api/v1/client/invitations/$token/accept", ['consent' => true])->assertSuccessful();

        return Relationship::where('client_id', $user->client->id)->firstOrFail();
    }

    public function test_permanent_qr_referral_discounts_and_promo_codes(): void
    {
        $trainer = $this->trainer();
        $url = $this->as($trainer->user)->getJson('/api/v1/trainer/qr')->assertOk()->json('url');
        $this->postJson('/api/v1/trainer/referral', ['percent' => 10])->assertOk();
        $package = Package::create(['trainer_id' => $trainer->id, 'name' => 'Ten', 'price_minor' => 100000, 'session_count' => 10, 'validity_days' => 30]);
        $this->postJson('/api/v1/trainer/promo-codes', ['code' => 'new25', 'percent' => 25, 'max_uses' => 1])->assertSuccessful();

        // The same permanent code connects more than one person.
        $ram = $this->client('Ram');
        $first = $this->join($ram, $url);
        $this->assertSame('active', $first->status);
        $this->join($this->client('Hari'), $url);

        $referral = $this->as($ram)->getJson('/api/v1/client/referral')->assertOk()->json('url');
        $sita = $this->client('Sita');
        $this->assertSame($first->id, $this->join($sita, $referral)->referred_by);

        // The friend gets the referral discount; a better promo code replaces it.
        $this->as($sita)->postJson("/api/v1/client/packages/{$package->id}")->assertSuccessful()->assertJsonPath('amount_minor', 90000);
        $this->postJson("/api/v1/client/packages/{$package->id}", ['promo_code' => 'NEW25'])->assertSuccessful()->assertJsonPath('amount_minor', 75000);
        $this->assertSame(1, ClientInvoice::count());

        // The code is used up for everyone else.
        $this->as($ram)->postJson("/api/v1/client/packages/{$package->id}", ['promo_code' => 'NEW25'])->assertStatus(422);

        // The referrer is rewarded once the friend has paid.
        $this->getJson('/api/v1/client/billing')->assertOk()->assertJsonPath('packages.0.discount_minor', 0);
        ClientInvoice::query()->update(['status' => 'paid']);
        $this->getJson('/api/v1/client/billing')->assertJsonPath('packages.0.discount_minor', 10000);

        // Resetting the code stops the old one.
        $this->as($trainer->user)->postJson('/api/v1/trainer/qr/reset')->assertOk();
        $this->getJson('/api/v1/invitations/'.basename($url).'/preview')->assertNotFound();
    }

    public function test_invitations_are_emailed_to_a_list(): void
    {
        $trainer = $this->trainer();
        $this->as($trainer->user)->postJson('/api/v1/trainer/invitations/email', ['emails' => "a@test.local, b@test.local\nnot-an-email"])
            ->assertOk()->assertJsonCount(2, 'sent')->assertJsonPath('failed.0', 'not-an-email');
        $this->assertSame(2, Invitation::whereNotNull('email')->count());
    }
}
