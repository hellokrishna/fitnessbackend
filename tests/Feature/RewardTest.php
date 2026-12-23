<?php

namespace Tests\Feature;

use App\Domain\Billing;
use App\Domain\Points;
use App\Domain\Refunds;
use App\Models\ClientInvoice;
use App\Models\ClientProfile;
use App\Models\Package;
use App\Models\Payment;
use App\Models\PaymentProof;
use App\Models\PlatformInvoice;
use App\Models\PlatformPlan;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RewardTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        static $n = 0;
        $n++;
        $user = new User(['name' => "$role $n", 'email' => "$role$n@example.test", 'password' => 'password-123456']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function trainer(bool $operational = true): TrainerProfile
    {
        $t = TrainerProfile::create([
            'user_id' => $this->user('trainer')->id, 'display_name' => 'Coach', 'review_state' => 'approved', 'commercial_state' => 'active',
        ]);
        if ($operational) {
            $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000]);
            TrainerSubscription::create(['trainer_id' => $t->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(),
                'terms' => ['name' => 'Test', 'commission_bps' => 0, 'client_limit' => null, 'grace_days' => 3, 'billing_interval' => 'monthly']]);
        }

        return $t->fresh();
    }

    private function client(TrainerProfile $t, ?string $referredBy = null): Relationship
    {
        $profile = ClientProfile::create(['user_id' => $this->user('client')->id]);

        return Relationship::create(['trainer_id' => $t->id, 'client_id' => $profile->id, 'status' => 'active', 'referred_by' => $referredBy]);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    private function buy(Relationship $rel, Package $package, array $data = []): ClientInvoice
    {
        $id = $this->as($rel->client->user)->postJson("/api/v1/client/packages/{$package->id}", $data)->assertSuccessful()->json('id');

        return ClientInvoice::findOrFail($id);
    }

    private function pay(ClientInvoice $invoice): Payment
    {
        $proof = PaymentProof::create(['invoice_id' => $invoice->id, 'amount_minor' => $invoice->amount_minor, 'paid_on' => now(), 'proof_path' => 'x']);

        return Billing::verifyClientPayment($proof, $invoice->amount_minor, $invoice->relationship->trainer->user);
    }

    public function test_clients_earn_from_purchases_and_referrals_and_spend_points(): void
    {
        $t = $this->trainer();
        $this->as($t->user)->postJson('/api/v1/trainer/rewards', [
            'rewards_on' => true, 'points_workout' => 10, 'points_referral' => 100, 'points_purchase' => 50,
        ])->assertOk();
        $package = Package::create(['trainer_id' => $t->id, 'name' => 'Pack', 'price_minor' => 100000, 'session_count' => 5, 'validity_days' => 30]);
        $referrer = $this->client($t);
        $friend = $this->client($t, $referrer->id);

        $payment = $this->pay($this->buy($friend, $package));
        $this->assertSame(50, Points::balance($friend->id));
        $this->assertSame(100, Points::balance($referrer->id));

        // Rs 1 a point: 100 points take Rs 100 off, and are only taken once.
        $invoice = $this->buy($referrer, $package, ['use_points' => true]);
        $this->assertSame(90000, $invoice->amount_minor);
        $this->assertSame(90000, $this->buy($referrer, $package, ['use_points' => true])->amount_minor);
        $this->assertSame(0, Points::balance($referrer->id));

        Refunds::void($invoice, 'wrong package', $t->user);
        $this->assertSame(100, Points::balance($referrer->id));

        // A full refund takes back what the money earned.
        Refunds::refund($payment, [
            'amount_minor' => $payment->amount_minor, 'type' => 'refund', 'reason' => 'moved', 'refunded_on' => now()->toDateString(), 'request_key' => 'a',
        ], $t->user);
        $this->assertSame(0, Points::balance($friend->id));
        $this->assertSame(0, Points::balance($referrer->id));
    }

    public function test_workout_points_are_given_once_and_only_when_the_trainer_turns_rewards_on(): void
    {
        $t = $this->trainer();
        $rel = $this->client($t);
        $this->assertSame(0, Points::workoutDone($rel, 'w1'));

        $t->forceFill(['rewards_on' => true])->save();
        $rel = $rel->fresh();
        $this->assertSame(10, Points::workoutDone($rel, 'w1'));
        $this->assertSame(0, Points::workoutDone($rel, 'w1'));
        $this->assertSame(10, Points::balance($rel->id));
    }

    public function test_inviting_a_trainer_earns_points_after_they_pay_and_points_cut_the_nexis_invoice(): void
    {
        $inviter = $this->trainer(false); // has not paid Nexis yet
        $url = $this->as($inviter->user)->getJson('/api/v1/trainer/rewards')->assertOk()->json('invite_url');
        $code = substr($url, strpos($url, 'ref=') + 4);
        $invited = $this->trainer(false);
        $this->as($invited->user)->postJson('/api/v1/trainer/rewards/code', ['code' => $code])->assertOk();
        $this->as($inviter->user)->postJson('/api/v1/trainer/rewards/code', ['code' => $code])->assertStatus(422);
        $this->assertSame(0, Points::balance($inviter->id));

        $plan = PlatformPlan::create(['name' => 'Pro', 'billing_interval' => 'monthly', 'price_minor' => 200000]);
        $subscribe = fn (TrainerProfile $t) => PlatformInvoice::findOrFail(
            $this->as($t->user)->postJson('/api/v1/trainer/subscribe', ['plan_id' => $plan->id, 'accept_terms' => true])->assertSuccessful()->json('id'));
        $first = $subscribe($invited);
        $first->update(['status' => 'submitted']);
        Billing::settlePlatformInvoice($first, $this->user('super_admin'));

        $this->assertSame(500, Points::balance($inviter->id));
        $this->assertSame(200, Points::balance($invited->id));

        $invoice = $subscribe($inviter);
        $this->as($inviter->user)->postJson("/api/v1/trainer/invoices/{$invoice->id}/points")->assertOk()->assertJsonPath('amount_minor', 150000);
        $this->assertSame(0, Points::balance($inviter->id));

        // Choosing again voids that invoice and gives the points back.
        $subscribe($inviter);
        $this->assertSame(500, Points::balance($inviter->id));
    }
}
