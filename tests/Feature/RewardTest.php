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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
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
            'rewards_on' => true, 'points_referral' => 9999, // ignored: only the Super Admin sets amounts
        ])->assertOk()->assertJsonPath('client_rules.points_referral', 100);
        $package = Package::create(['trainer_id' => $t->id, 'name' => 'Pack', 'price_minor' => 100000, 'session_count' => 5, 'validity_days' => 30]);
        $referrer = $this->client($t);
        $friend = $this->client($t, $referrer->id);

        $payment = $this->pay($this->buy($friend, $package));
        $this->assertSame(50, Points::balance($friend->id));
        $this->assertSame(100, Points::balance($referrer->id));

        $this->as($referrer->client->user)->getJson('/api/v1/client/referral')->assertOk()
            ->assertJsonPath('joined', 1)->assertJsonPath('points.rewards_on', true)
            ->assertJsonPath('points.balance', 100)->assertJsonPath('points.collected', 100)->assertJsonPath('points.redeemed', 0)
            ->assertJsonPath('points.points_referral', 100);

        // Rs 1 a point: 100 points take Rs 100 off, and are only taken once.
        $invoice = $this->buy($referrer, $package, ['use_points' => true]);
        $this->assertSame(90000, $invoice->amount_minor);
        $this->assertSame(90000, $this->buy($referrer, $package, ['use_points' => true])->amount_minor);
        $this->assertSame(0, Points::balance($referrer->id));

        $this->as($referrer->client->user)->getJson('/api/v1/client/billing')->assertOk()
            ->assertJsonPath('points.balance', 0)->assertJsonPath('points.collected', 100)->assertJsonPath('points.redeemed', 100);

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
        $this->assertSame(500, Points::balance($inviter->id));
        $this->assertSame(200, Points::balance($invited->id));

        $plan = PlatformPlan::create(['name' => 'Pro', 'billing_interval' => 'monthly', 'price_minor' => 200000]);
        $subscribe = fn (TrainerProfile $t) => PlatformInvoice::findOrFail(
            $this->as($t->user)->postJson('/api/v1/trainer/subscribe', ['plan_id' => $plan->id, 'accept_terms' => true])->assertSuccessful()->json('id'));
        $first = $subscribe($invited);
        $first->update(['status' => 'submitted']);
        Billing::settlePlatformInvoice($first, $this->user('super_admin'));

        $this->assertSame(500, Points::balance($inviter->id));
        $this->assertSame(200, Points::balance($invited->id));
        $this->as($inviter->user)->getJson('/api/v1/trainer/rewards')->assertOk()->assertJsonPath('invited', 1)
            ->assertJsonPath('balance', 500)->assertJsonPath('collected', 500)->assertJsonPath('redeemed', 0);

        $invoice = $subscribe($inviter);
        $this->as($inviter->user)->postJson("/api/v1/trainer/invoices/{$invoice->id}/points")->assertOk()->assertJsonPath('amount_minor', 150000);
        $this->assertSame(0, Points::balance($inviter->id));
        $this->as($inviter->user)->getJson('/api/v1/trainer/rewards')->assertOk()
            ->assertJsonPath('balance', 0)->assertJsonPath('collected', 500)->assertJsonPath('redeemed', 500);

        // Choosing again voids that invoice and gives the points back.
        $subscribe($inviter);
        $this->assertSame(500, Points::balance($inviter->id));
    }

    public function test_independent_clients_can_invite_but_do_not_have_trainer_funded_points(): void
    {
        $user = $this->user('client');
        ClientProfile::create(['user_id' => $user->id]);

        $this->as($user->fresh())->getJson('/api/v1/client/referral')->assertOk()
            ->assertJsonPath('trainer_name', null)->assertJsonPath('points.rewards_on', false)
            ->assertJsonPath('points.balance', 0)->assertJsonPath('points.collected', 0)->assertJsonPath('points.redeemed', 0)
            ->assertJsonPath('points.history', []);
    }

    public function test_only_the_super_admin_sets_how_many_points_each_action_gets(): void
    {
        $rules = ['workout' => 25, 'purchase' => 60, 'referral' => 120, 'trainer_referral' => 800, 'trainer_welcome' => 300, 'trainer_trainee' => 150, 'value_minor' => 200, 'max_percent' => 40];
        $t = $this->trainer();
        $this->as($t->user)->postJson('/api/v1/admin/reward-rules', $rules)->assertForbidden();
        $t->forceFill(['rewards_on' => true])->save();
        $rel = $this->client($t);
        $this->assertSame(10, Points::workoutDone($rel, 'before'));

        $this->as($this->user('super_admin')->fresh())->postJson('/api/v1/admin/reward-rules', $rules)->assertOk()->assertJson($rules);

        $this->assertSame(25, Points::workoutDone($rel, 'after'));
        $this->assertSame(0, Points::workoutDone($rel, 'before')); // already paid at the old rate
        $this->assertSame(20000, Points::worth(100));
        $this->as($t->user)->getJson('/api/v1/trainer/rewards')->assertJsonPath('referral_points', 800)->assertJsonPath('client_rules.points_workout', 25);
    }

    public function test_invitation_points_follow_whether_the_person_joins_as_trainer_or_trainee(): void
    {
        $inviter = $this->trainer(false);
        $code = Points::trainerCode($inviter);
        $origin = ['Origin' => config('nexis.frontend_url')];
        $signup = fn (string $role, string $email) => $this->postJson('/api/v1/auth/register', [
            'name' => 'Invited '.$role, 'email' => $email, 'password' => 'password-123456',
            'password_confirmation' => 'password-123456', 'role' => $role, 'accept_terms' => true, 'ref' => $code,
        ], $origin)->assertCreated();
        $verify = function (string $email) {
            $user = User::where('email', $email)->firstOrFail();
            $this->get(\Illuminate\Support\Facades\URL::temporarySignedRoute('verification.verify', now()->addHour(),
                ['id' => $user->id, 'hash' => sha1($user->email)], absolute: false))->assertRedirect();
        };

        $signup('trainer', 'joined-trainer@example.test');
        $signup('client', 'joined-trainee@example.test');
        $this->assertSame(0, Points::balance($inviter->id));

        $verify('joined-trainer@example.test');
        $this->assertSame(500, Points::balance($inviter->id));
        $this->assertSame(200, Points::balance(TrainerProfile::where('user_id', User::where('email', 'joined-trainer@example.test')->value('id'))->value('id')));

        $verify('joined-trainee@example.test');
        $this->assertSame(600, Points::balance($inviter->id));
        $this->as($inviter->user)->getJson('/api/v1/trainer/rewards')->assertOk()
            ->assertJsonPath('invited', 2)->assertJsonPath('trainee_points', 100)->assertJsonPath('balance', 600);
        $this->assertSame($inviter->id, User::where('email', 'joined-trainee@example.test')->first()->client->referred_by_trainer);
    }

    public function test_a_trainer_emails_an_invitation_to_another_trainer(): void
    {
        $t = $this->trainer(false);
        Mail::shouldReceive('raw')->once()->withArgs(fn (string $body) => str_contains($body, 'signup?ref=') && str_contains($body, 'email=new%40example.test') && str_contains($body, 'trainer or as a trainee'));

        $this->as($t->user)->postJson('/api/v1/trainer/rewards/invite', ['email' => ' New@Example.test '])->assertOk()->assertJsonPath('sent', 'new@example.test');
        $this->as($t->user)->postJson('/api/v1/trainer/rewards/invite', ['email' => $t->user->email])->assertStatus(422);
        $this->as($t->user)->postJson('/api/v1/trainer/rewards/invite', ['email' => 'nope'])->assertStatus(422);
    }

    public function test_admins_hear_of_new_trainers_and_a_proof_needs_no_reference(): void
    {
        Storage::fake('local');
        $admin = $this->user('super_admin');
        $this->postJson('/api/v1/auth/register', [
            'name' => 'New Coach', 'email' => 'coach@example.test', 'password' => 'password-123456',
            'password_confirmation' => 'password-123456', 'role' => 'trainer', 'accept_terms' => true,
        ], ['Origin' => config('nexis.frontend_url')])->assertCreated();
        $this->assertDatabaseHas('notices', ['user_id' => $admin->id, 'title' => 'New trainer signed up: New Coach']);

        $t = $this->trainer(false);
        $plan = PlatformPlan::create(['name' => 'Pro', 'billing_interval' => 'monthly', 'price_minor' => 200000]);
        $id = $this->as($t->user)->postJson('/api/v1/trainer/subscribe', ['plan_id' => $plan->id, 'accept_terms' => true])->assertSuccessful()->json('id');
        $this->as($t->user)->post("/api/v1/trainer/invoices/$id/proof", ['proof' => UploadedFile::fake()->image('r.jpg')], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame('submitted', PlatformInvoice::findOrFail($id)->status);
        $this->assertDatabaseHas('notices', ['user_id' => $admin->id, 'link' => '/admin/invoices']);
    }
}
