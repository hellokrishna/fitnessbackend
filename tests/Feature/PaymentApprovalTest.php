<?php

namespace Tests\Feature;

use App\Models\PlatformInvoice;
use App\Models\PlatformPlan;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_confirming_the_payment_unlocks_an_unreviewed_trainer(): void
    {
        [$user, $trainer] = $this->confirmPayment('draft');

        $this->assertSame('approved', $trainer->fresh()->review_state);
        $this->assertTrue((bool) $trainer->fresh()->listed);
        $this->actingAs($user->fresh())->postJson('/api/v1/trainer/invitations', [])->assertSuccessful();
        $this->assertSame([$trainer->id], array_column($this->getJson('/api/v1/public/trainers')->assertOk()->json(), 'id'));
    }

    public function test_confirming_the_payment_does_not_lift_a_suspension(): void
    {
        [$user, $trainer] = $this->confirmPayment('suspended');

        $this->assertSame('suspended', $trainer->fresh()->review_state);
        $this->actingAs($user->fresh())->postJson('/api/v1/trainer/invitations', [])->assertForbidden();
    }

    private function confirmPayment(string $reviewState): array
    {
        $admin = $this->user('super_admin');
        $user = $this->user('trainer');
        $trainer = TrainerProfile::create(['user_id' => $user->id, 'display_name' => 'Coach', 'review_state' => $reviewState]);
        $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000, 'commission_bps' => 500, 'grace_days' => 3]);
        $sub = TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id,
            'terms' => ['name' => 'Test', 'commission_bps' => 500, 'client_limit' => 15, 'grace_days' => 3, 'billing_interval' => 'monthly']]);
        $invoice = PlatformInvoice::create(['trainer_id' => $trainer->id, 'subscription_id' => $sub->id, 'number' => 'NX-TEST', 'currency' => 'NPR', 'amount_minor' => 1000]);
        $invoice->update(['status' => 'submitted']);

        $this->actingAs($admin->fresh())->postJson("/api/v1/admin/invoices/{$invoice->id}/review", ['decision' => 'confirm'])->assertSuccessful();
        $this->app['auth']->forgetGuards();

        return [$user, $trainer];
    }

    private function user(string $role): User
    {
        $user = new User(['name' => ucfirst($role), 'email' => uniqid().'@test.local', 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }
}
