<?php

namespace Tests\Feature;

use App\Domain\Billing;
use App\Domain\Refunds;
use App\Models\Appointment;
use App\Models\ClientInvoice;
use App\Models\ClientPackage;
use App\Models\ClientProfile;
use App\Models\Package;
use App\Models\Payment;
use App\Models\PaymentProof;
use App\Models\PlatformPlan;
use App\Models\PromoCode;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** One test for each defect found in review, so none comes back. */
class RegressionTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        static $n = 0;
        $n++;
        $user = new User(['name' => "$role $n", 'email' => "fix-$role$n@example.test", 'password' => 'password-123456']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user->refresh();
    }

    private function connection(): Relationship
    {
        $t = TrainerProfile::create(['user_id' => $this->user('trainer')->id, 'display_name' => 'Coach', 'timezone' => 'Asia/Kathmandu',
            'review_state' => 'approved', 'commercial_state' => 'active']);
        $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        TrainerSubscription::create(['trainer_id' => $t->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
            'terms' => ['name' => 'Test', 'commission_bps' => 0, 'client_limit' => null, 'grace_days' => 3, 'billing_interval' => 'monthly']]);
        $client = ClientProfile::create(['user_id' => $this->user('client')->id, 'timezone' => 'Asia/Kathmandu']);

        return Relationship::create(['trainer_id' => $t->id, 'client_id' => $client->id, 'status' => 'active']);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    private function package(Relationship $rel, int $sessions = 10): Package
    {
        return Package::create(['trainer_id' => $rel->trainer_id, 'name' => 'Ten', 'price_minor' => 100000, 'session_count' => $sessions, 'validity_days' => 30]);
    }

    private function buy(Relationship $rel, Package $package, array $data = []): ClientInvoice
    {
        $id = $this->as($rel->client->user)->postJson("/api/v1/client/packages/{$package->id}", $data)->assertSuccessful()->json('id');

        return ClientInvoice::findOrFail($id);
    }

    private function proof(ClientInvoice $invoice): PaymentProof
    {
        return PaymentProof::create(['invoice_id' => $invoice->id, 'amount_minor' => $invoice->amount_minor, 'paid_on' => now(), 'proof_path' => 'x.png']);
    }

    public function test_the_connection_reads_committed_rows_after_locking(): void
    {
        $this->assertSame('READ-COMMITTED', DB::selectOne('select @@session.transaction_isolation as level')->level);
    }

    public function test_small_refunds_remove_no_more_credits_than_one_large_one(): void
    {
        $rel = $this->connection();
        $invoice = $this->buy($rel, $this->package($rel));
        $payment = Billing::verifyClientPayment($this->proof($invoice), 100000, $rel->trainer->user);

        foreach (['a', 'b'] as $key) {
            Refunds::refund($payment, ['amount_minor' => 5000, 'type' => 'refund', 'reason' => 'x', 'refunded_on' => now()->toDateString(), 'request_key' => $key], $rel->trainer->user);
        }

        $this->assertSame(9, (int) ClientPackage::where('invoice_id', $invoice->id)->firstOrFail()->ledger()->sum('delta'));
    }

    public function test_an_unpaid_invoice_can_be_cancelled_and_frees_its_promo_code(): void
    {
        $rel = $this->connection();
        $package = $this->package($rel);
        $promo = PromoCode::create(['trainer_id' => $rel->trainer_id, 'code' => 'ONCE', 'percent' => 20, 'max_uses' => 1]);
        $invoice = $this->buy($rel, $package, ['promo_code' => 'ONCE']);

        $this->postJson("/api/v1/client/invoices/{$invoice->id}/cancel")->assertOk()->assertJsonPath('status', 'void');
        $this->assertSame(80000, $this->buy($rel, $package, ['promo_code' => 'ONCE'])->amount_minor);
        $this->assertSame(1, \App\Domain\Discounts::uses($promo));
    }

    public function test_an_invoice_with_a_payment_waiting_cannot_be_cancelled(): void
    {
        $rel = $this->connection();
        $invoice = $this->buy($rel, $this->package($rel));
        $this->proof($invoice);

        $this->postJson("/api/v1/client/invoices/{$invoice->id}/cancel")->assertStatus(409);
    }

    public function test_disconnecting_closes_unpaid_invoices_but_keeps_ones_with_a_proof(): void
    {
        $rel = $this->connection();
        $unpaid = $this->buy($rel, $this->package($rel));
        $waiting = $this->buy($rel, $this->package($rel));
        $this->proof($waiting);

        $this->deleteJson("/api/v1/client/connections/{$rel->id}")->assertOk();

        $this->assertSame('void', $unpaid->fresh()->status);
        $this->assertSame('issued', $waiting->fresh()->status);
    }

    public function test_a_code_already_on_an_invoice_survives_being_switched_off(): void
    {
        $rel = $this->connection();
        $package = $this->package($rel);
        $promo = PromoCode::create(['trainer_id' => $rel->trainer_id, 'code' => 'KEEP', 'percent' => 20]);
        DB::table('point_entries')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'owner_id' => $rel->id, 'delta' => 5, 'reason' => 'x', 'ref' => 'x', 'key' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $this->buy($rel, $package, ['promo_code' => 'KEEP']);
        $promo->update(['is_active' => false]);

        $this->assertSame('KEEP', $this->buy($rel, $package, ['use_points' => true])->terms['promo_code']);
    }

    public function test_a_client_cannot_cancel_a_session_that_has_started(): void
    {
        $rel = $this->connection();
        $appointment = Appointment::create(['relationship_id' => $rel->id, 'trainer_id' => $rel->trainer_id, 'starts_at' => now()->subHour(),
            'ends_at' => now(), 'mode' => 'online', 'status' => 'confirmed']);

        $this->as($rel->client->user)->postJson("/api/v1/appointments/{$appointment->id}", ['action' => 'cancel'])->assertStatus(409);
        $this->as($rel->trainer->user)->postJson("/api/v1/appointments/{$appointment->id}", ['action' => 'no_show'])->assertOk();
    }

    public function test_verifying_after_a_disconnect_assigns_no_plan(): void
    {
        $rel = $this->connection();
        $program = \App\Models\Program::create(['trainer_id' => $rel->trainer_id, 'name' => 'P', 'progression' => 'sequential',
            'days' => [['title' => 'D', 'day_offset' => 0, 'exercises' => []]]]);
        $package = $this->package($rel);
        $package->update(['program_id' => $program->id]);
        $invoice = $this->buy($rel, $package);
        $proof = $this->proof($invoice);
        $rel->update(['status' => 'ended']);

        Billing::verifyClientPayment($proof, $invoice->amount_minor, $rel->trainer->user);

        $this->assertSame(0, \App\Models\Assignment::where('relationship_id', $rel->id)->count());
        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->count());
    }

    public function test_a_password_reset_stops_push_to_every_device(): void
    {
        $user = $this->user('client');
        \App\Models\PushSubscription::create(['user_id' => $user->id, 'endpoint' => 'https://push.test/x', 'endpoint_hash' => hash('sha256', 'x'),
            'public_key' => 'k', 'auth_token' => 'a', 'session_hash' => 'h']);

        $this->postJson('/api/v1/auth/password/reset', ['token' => \Illuminate\Support\Facades\Password::createToken($user), 'email' => $user->email,
            'password' => 'a-new-password-1', 'password_confirmation' => 'a-new-password-1'])->assertOk();

        $this->assertSame(0, \App\Models\PushSubscription::where('user_id', $user->id)->count());
    }

    public function test_a_bad_verification_link_goes_back_to_the_app(): void
    {
        $user = $this->user('client');
        $user->forceFill(['email_verified_at' => null])->save();

        $this->get("/api/v1/auth/verify/{$user->id}/".sha1($user->email).'?signature=wrong')
            ->assertRedirect(config('nexis.frontend_url').'/login?verify=expired');
        $this->assertFalse($user->fresh()->hasVerifiedEmail());

        $this->get(\Illuminate\Support\Facades\URL::temporarySignedRoute('verification.verify', now()->addHour(),
            ['id' => $user->id, 'hash' => sha1($user->email)], absolute: false))
            ->assertRedirect(config('nexis.frontend_url').'/login?verified=1');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_a_password_reset_also_verifies_the_email(): void
    {
        $user = $this->user('client');
        $user->forceFill(['email_verified_at' => null])->save();

        $this->postJson('/api/v1/auth/password/reset', ['token' => \Illuminate\Support\Facades\Password::createToken($user), 'email' => $user->email,
            'password' => 'a-new-password-1', 'password_confirmation' => 'a-new-password-1'])->assertOk();

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_badly_shaped_input_is_refused_instead_of_crashing(): void
    {
        $rel = $this->connection();

        $this->as($rel->trainer->user)->postJson('/api/v1/trainer/promo-codes', ['code' => ['a'], 'percent' => 10])->assertStatus(422);
        $this->getJson('/api/v1/trainer/clients?q[]=a')->assertStatus(422);
        $this->getJson('/api/v1/trainer/exercises?q[]=a')->assertStatus(422);
        $this->as($rel->client->user)->getJson('/api/v1/client/foods?q[]=a')->assertStatus(422);
    }
}
