<?php

namespace Tests\Feature;

use App\Domain\Lifecycle;
use App\Models\ClientInvoice;
use App\Models\ClientPackage;
use App\Models\ClientProfile;
use App\Models\CommissionEntry;
use App\Models\CommissionStatement;
use App\Models\CreditLedger;
use App\Models\Feature;
use App\Models\Meal;
use App\Models\Measurement;
use App\Models\Notice;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\PlatformInvoice;
use App\Models\PlatformPlan;
use App\Models\Relationship;
use App\Models\TrainerFeatureOverride;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FinanceTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function user(string $role, ?string $name = null): User
    {
        $user = new User(['name' => $name ?? ucfirst($role).' '.uniqid(), 'email' => uniqid().'@test.local', 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function trainer(): User
    {
        $user = $this->user('trainer');
        $trainer = TrainerProfile::create(['user_id' => $user->id, 'display_name' => $user->name, 'review_state' => 'approved', 'commercial_state' => 'active']);
        $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000, 'commission_bps' => 250, 'grace_days' => 3]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(),
            'terms' => ['name' => 'Test', 'commission_bps' => 250, 'client_limit' => null, 'grace_days' => 3, 'billing_interval' => 'monthly']]);

        return $user;
    }

    private function client(User $trainer, array $consent = [], ?string $name = null): array
    {
        $user = $this->user('client', $name);
        $client = ClientProfile::create(['user_id' => $user->id]);
        $rel = Relationship::create($consent + ['trainer_id' => $trainer->trainer->id, 'client_id' => $client->id, 'status' => 'active', 'started_at' => now()]);

        return [$user, $rel];
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user->fresh());
    }

    /** A verified payment on a package of 8 sessions priced NPR 8,000. */
    private function paid(User $trainer, User $client, int $amount = 800000): array
    {
        $package = $this->as($trainer)->postJson('/api/v1/trainer/packages', ['name' => '8 sessions '.uniqid(), 'price_minor' => 800000, 'session_count' => 8, 'validity_days' => 60])->json('id');
        $invoice = $this->as($client)->postJson("/api/v1/client/packages/$package")->assertCreated()->json('id');
        $this->pay($trainer, $client, $invoice, $amount)->assertSuccessful();

        return [$invoice, Payment::where('invoice_id', $invoice)->latest('id')->first()];
    }

    private function pay(User $trainer, User $client, string $invoice, int $amount)
    {
        $proof = $this->as($client)->post("/api/v1/client/invoices/$invoice/proof",
            ['amount_minor' => $amount, 'paid_on' => now()->toDateString(), 'proof' => UploadedFile::fake()->image('p.jpg')], ['Accept' => 'application/json'])->json('id');

        return $this->as($trainer)->postJson("/api/v1/trainer/proofs/$proof", ['decision' => 'verify', 'amount_minor' => $amount]);
    }

    private function submitOnClosed(User $client, string $invoice)
    {
        return $this->as($client)->post("/api/v1/client/invoices/$invoice/proof",
            ['amount_minor' => 1, 'paid_on' => now()->toDateString(), 'proof' => UploadedFile::fake()->image('p.jpg')], ['Accept' => 'application/json']);
    }

    private function refund(User $trainer, Payment $payment, int $amount, array $extra = [])
    {
        return $this->as($trainer)->postJson("/api/v1/trainer/finance/payments/{$payment->id}/refund", $extra + [
            'type' => 'refund', 'amount_minor' => $amount, 'reason' => 'Client moved away', 'refunded_on' => now()->toDateString(), 'request_key' => uniqid(),
        ]);
    }

    public function test_super_admin_sees_trainee_package_proofs_but_does_not_review_them(): void
    {
        Storage::fake('local');
        $trainer = $this->trainer();
        [$client] = $this->client($trainer);
        $this->paid($trainer, $client);
        $admin = $this->user('super_admin');

        $row = $this->as($admin)->getJson('/api/v1/admin/payments')->assertOk()
            ->assertJsonPath('0.type', 'package')->assertJsonPath('0.status', 'approved')
            ->assertJsonPath('0.review_url', null)->assertJsonPath('0.amount_minor', 800000)->json('0');
        $this->get($row['proof_url'])->assertOk();
        $this->assertTrue(\App\Models\AuditEvent::where('action', 'payment.proof_viewed')->exists());
        $this->as($client)->get($row['proof_url'], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_refunds_are_compensating_records_that_adjust_credits_and_commission(): void
    {
        Storage::fake('local');
        $trainer = $this->trainer();
        [$client] = $this->client($trainer);
        [$invoice, $payment] = $this->paid($trainer, $client);

        $this->refund($trainer, $payment, 200000, ['request_key' => 'r1'])->assertSuccessful();
        $this->refund($trainer, $payment, 200000, ['request_key' => 'r1'])->assertSuccessful(); // retried submit
        $this->assertSame(1, PaymentReversal::count());
        $this->assertSame(6, (int) CreditLedger::sum('delta'));
        $this->assertSame(15000, (int) CommissionEntry::sum('amount_minor'));
        $this->assertSame('part_refunded', ClientInvoice::find($invoice)->status);
        $this->assertSame(800000, $payment->fresh()->amount_minor); // the receipt is untouched

        $this->refund($trainer, $payment, 600001)->assertStatus(422);
        $this->refund($trainer, $payment, 100000, ['credits_to_remove' => 7])->assertStatus(422);
        $this->refund($trainer, $payment, 600000)->assertSuccessful();
        $this->assertSame(0, (int) CreditLedger::sum('delta'));
        $this->assertSame(0, (int) CommissionEntry::sum('amount_minor'));
        $this->assertSame(3, CommissionEntry::count());
        $this->assertSame('refunded', ClientInvoice::find($invoice)->status);
        $this->assertFalse(ClientPackage::first()->expires_at->isFuture());
        $this->assertSame(1, Payment::count());

        // A closed invoice cannot take new money.
        $this->submitOnClosed($client, $invoice)->assertStatus(409);
        $this->as($client)->getJson('/api/v1/client/finance/reversals')->assertOk()->assertJsonCount(2);
    }

    public function test_credits_already_used_are_never_driven_negative(): void
    {
        Storage::fake('local');
        $trainer = $this->trainer();
        [$client] = $this->client($trainer);
        [, $payment] = $this->paid($trainer, $client);
        CreditLedger::create(['client_package_id' => ClientPackage::first()->id, 'event' => 'consume', 'delta' => -7, 'source_key' => 'test-used']);

        $this->refund($trainer, $payment, 800000)->assertSuccessful()->assertJsonPath('credits_removed', 1);
        $this->assertSame(0, (int) CreditLedger::sum('delta'));
    }

    public function test_void_only_applies_to_unpaid_invoices_and_tenants_are_isolated(): void
    {
        Storage::fake('local');
        $a = $this->trainer();
        $b = $this->trainer();
        [$client] = $this->client($a);
        [, $payment] = $this->paid($a, $client, 300000); // partial
        $invoice = $payment->invoice_id;
        $this->assertSame('partially_paid', ClientInvoice::find($invoice)->status);
        $this->assertSame(0, ClientPackage::count());

        $this->refund($b, $payment, 100)->assertNotFound();
        $this->as($b)->postJson("/api/v1/trainer/finance/invoices/$invoice/void", ['reason' => 'x'])->assertNotFound();
        $this->as($client)->postJson("/api/v1/trainer/finance/invoices/$invoice/void", ['reason' => 'x'])->assertForbidden();
        $this->as($a)->postJson("/api/v1/trainer/finance/invoices/$invoice/void", ['reason' => 'Wrong package'])->assertStatus(409);

        // Reversing the bounced partial payment reopens the invoice, which can then be voided.
        $this->refund($a, $payment, 300000, ['type' => 'reversal'])->assertSuccessful();
        $this->assertSame('issued', ClientInvoice::find($invoice)->status);
        $this->as($a)->postJson("/api/v1/trainer/finance/invoices/$invoice/void", ['reason' => 'Wrong package'])->assertOk()->assertJsonPath('status', 'void');
        $this->submitOnClosed($client, $invoice)->assertStatus(409);
        $this->as($b)->getJson('/api/v1/trainer/finance/reversals')->assertOk()->assertExactJson([]);
    }

    public function test_commission_statement_settlement_flow(): void
    {
        Storage::fake('local');
        $trainer = $this->trainer();
        $other = $this->trainer();
        $admin = $this->user('super_admin');
        [$client] = $this->client($trainer);
        [, $payment] = $this->paid($trainer, $client);
        $today = now('Asia/Kathmandu')->toDateString();

        $this->as($trainer)->postJson('/api/v1/admin/finance/commissions/generate', ['period_end' => $today])->assertForbidden();
        $this->as($admin)->postJson('/api/v1/admin/finance/commissions/generate', ['period_end' => $today])->assertOk()->assertJsonPath('created', 1);
        $this->as($admin)->postJson('/api/v1/admin/finance/commissions/generate', ['period_end' => $today])->assertOk()->assertJsonPath('created', 0);
        $statement = CommissionStatement::firstOrFail();
        $this->assertSame(20000, $statement->amount_minor);

        $proof = ['reference' => 'TXN-1', 'proof' => UploadedFile::fake()->image('s.jpg')];
        $this->as($other)->post("/api/v1/trainer/finance/commissions/{$statement->id}/proof", $proof, ['Accept' => 'application/json'])->assertNotFound();
        $this->as($admin)->postJson("/api/v1/admin/finance/commissions/{$statement->id}/review", ['decision' => 'confirm'])->assertStatus(409);
        $this->as($trainer)->post("/api/v1/trainer/finance/commissions/{$statement->id}/proof", $proof, ['Accept' => 'application/json'])->assertOk();
        $this->as($admin)->get("/api/v1/admin/finance/commissions/{$statement->id}/proof")->assertOk();
        $this->as($admin)->postJson("/api/v1/admin/finance/commissions/{$statement->id}/review", ['decision' => 'confirm'])->assertOk()->assertJsonPath('status', 'settled');
        $this->assertSame('settled', CommissionEntry::first()->status);

        // A refund after settlement becomes a credit carried into the next statement.
        $this->refund($trainer, $payment, 400000)->assertSuccessful();
        $this->as($admin)->postJson('/api/v1/admin/finance/commissions/generate', ['period_end' => $today])->assertOk()
            ->assertJsonPath('created', 0)->assertJsonPath('carried', 1);
        $this->as($trainer)->getJson('/api/v1/trainer/finance/commissions')->assertOk()->assertJsonPath('unbilled.0.amount_minor', -10000);
        $this->as($other)->getJson('/api/v1/trainer/finance/commissions')->assertOk()->assertJsonCount(0, 'statements');

        CommissionStatement::query()->update(['status' => 'issued', 'due_on' => now()->subDays(45)->toDateString()]);
        $this->as($admin)->getJson('/api/v1/admin/finance/commissions')->assertOk()->assertJsonPath('statements.data.0.bucket', '31-60 days');
        $this->assertFalse(\App\Domain\Access::operational($trainer->trainer->fresh()));
        $this->as($trainer)->getJson('/api/v1/trainer/clients')->assertForbidden();
        $this->as($trainer)->getJson('/api/v1/me')->assertOk()->assertJsonPath('trainer.commission_overdue', true);

        CommissionStatement::query()->update(['status' => 'submitted']);
        $this->assertTrue(\App\Domain\Access::operational($trainer->trainer->fresh()));
        $this->as($trainer)->getJson('/api/v1/trainer/clients')->assertOk();
    }

    public function test_previous_month_commission_is_billed_automatically(): void
    {
        $trainer = $this->trainer();
        [$client] = $this->client($trainer);
        $this->paid($trainer, $client);
        $this->user('super_admin');
        CommissionEntry::query()->update(['created_at' => now('Asia/Kathmandu')->subMonthNoOverflow()->startOfMonth()]);

        $this->assertSame(1, Lifecycle::run()['commission_statements']);
        $this->assertSame(0, Lifecycle::run()['commission_statements']);
        $this->assertSame(20000, CommissionStatement::firstOrFail()->amount_minor);
        $this->assertSame(now('Asia/Kathmandu')->endOfMonth()->toDateString(), CommissionStatement::firstOrFail()->due_on->toDateString());
    }

    public function test_lifecycle_jobs_are_idempotent_and_renewal_extends_the_period(): void
    {
        Storage::fake('local');
        $trainer = $this->trainer();
        [$client] = $this->client($trainer);
        $this->paid($trainer, $client);
        ClientPackage::query()->update(['expires_at' => now()->addDays(3)]);
        $admin = $this->user('super_admin');
        $current = TrainerSubscription::where('trainer_id', $trainer->trainer->id)->firstOrFail();
        $current->update(['ends_at' => now()->addDays(3)]);

        $first = Lifecycle::run();
        $this->assertSame(1, $first['renewal_invoices']);
        $this->assertSame(3, $first['reminders']); // subscription, package for client and trainer
        $notices = Notice::count();
        $this->artisan('nexis:billing-lifecycle')->assertSuccessful();
        $this->assertSame($notices, Notice::count());
        $this->assertSame(1, PlatformInvoice::count());

        $invoice = PlatformInvoice::firstOrFail();
        $this->assertSame(1000, $invoice->amount_minor); // no second onboarding fee
        $invoice->update(['status' => 'submitted']);
        $end = $current->fresh()->ends_at;
        $this->as($admin)->postJson("/api/v1/admin/invoices/{$invoice->id}/review", ['decision' => 'confirm'])->assertOk();
        $renewed = TrainerSubscription::find($invoice->subscription_id);
        $this->assertSame($end->toDateTimeString(), $renewed->starts_at->toDateTimeString());

        $this->travel(2)->months();
        Lifecycle::run();
        $this->assertSame('expired', $trainer->trainer->fresh()->commercial_state);
        $notices = Notice::count();
        Lifecycle::run();
        $this->assertSame($notices, Notice::count());
    }

    public function test_reports_are_scoped_exportable_and_gated(): void
    {
        Storage::fake('local');
        $a = $this->trainer();
        $b = $this->trainer();
        $admin = $this->user('super_admin');
        [$clientA] = $this->client($a, [], '=HYPERLINK("x")');
        [$clientB] = $this->client($b, [], 'Other Person');
        $this->paid($a, $clientA);

        $report = $this->as($a)->getJson('/api/v1/trainer/reports')->assertOk();
        $this->assertStringNotContainsString('Other Person', $report->getContent());
        $this->assertContains('exercises', $report->json('sections.*.key'));
        $csv = $this->as($a)->get('/api/v1/trainer/reports/export?section=payments')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $this->assertStringContainsString('8000.00', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('8000.00', $this->as($b)->get('/api/v1/trainer/reports/export?section=payments')->getContent());

        $this->as($clientA)->getJson('/api/v1/trainer/reports/export?section=payments')->assertForbidden();
        $own = $this->as($clientB)->getJson('/api/v1/client/reports')->assertOk();
        $this->assertSame([], collect($own->json('sections'))->firstWhere('key', 'receipts')['rows']);
        $this->as($clientA)->get('/api/v1/client/reports/export?section=receipts')->assertOk();
        $this->as($a)->getJson('/api/v1/admin/reports')->assertForbidden();
        $this->as($admin)->getJson('/api/v1/admin/reports')->assertOk();
        $this->as($admin)->get('/api/v1/admin/reports/export?section=commission')->assertOk();
        $this->as($a)->getJson('/api/v1/trainer/reports?from=2026-02-01&to=2026-01-01')->assertStatus(422);

        TrainerFeatureOverride::create(['trainer_id' => $a->trainer->id, 'feature_id' => Feature::where('key', 'reports.advanced')->value('id'),
            'state' => 'disable', 'note' => 'test', 'actor_id' => $admin->id]);
        $this->assertNotContains('exercises', $this->as($a)->getJson('/api/v1/trainer/reports')->assertOk()->json('sections.*.key'));
        $this->as($a)->get('/api/v1/trainer/reports/export?section=exercises', ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_timeline_respects_consent_and_tenancy(): void
    {
        $a = $this->trainer();
        $b = $this->trainer();
        [$client, $rel] = $this->client($a);
        Meal::create(['client_id' => $rel->client_id, 'eaten_on' => now()->toDateString(), 'meal_type' => 'lunch', 'items' => [['name' => 'Secret dal', 'servings' => 1]]]);
        Measurement::create(['client_id' => $rel->client_id, 'metric' => 'weight', 'value' => 71, 'unit' => 'kg', 'measured_on' => now()->toDateString()]);
        $url = "/api/v1/trainer/clients/{$rel->id}/timeline";

        $types = $this->as($a)->getJson($url)->assertOk()->assertJsonPath('withheld', [])->json('events.*.type');
        $this->assertContains('nutrition', $types);
        $this->assertContains('progress', $types);

        $rel->update(['share_nutrition' => false, 'share_progress' => false]);
        $response = $this->as($a)->getJson($url)->assertOk()->assertJsonPath('withheld', ['nutrition', 'progress']);
        $this->assertStringNotContainsString('Secret dal', $response->getContent());
        $this->assertNotContains('progress', $response->json('events.*.type'));

        $this->as($b)->getJson($url)->assertNotFound();
        $this->as($client)->getJson($url)->assertForbidden();
        $rel->update(['status' => 'ended']);
        $this->as($a)->getJson($url)->assertNotFound();
    }
}
