<?php

namespace Tests\Feature;

use App\Domain\Account\PushSender;
use App\Models\ClientProfile;
use App\Models\Notice;
use App\Models\NoticeDelivery;
use App\Models\PlatformSetting;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProofAlertTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_super_admin_is_emailed_the_receipt_once(): void
    {
        Storage::fake('local');
        $admin = $this->makeUser('super_admin', 'boss@example.com');
        $client = $this->makeUser('client', 'asha@example.com');
        config(['mail.default' => 'array', 'providers.push.public_key' => 'test-public', 'providers.push.private_key' => 'test-private']);
        PushSubscription::create(['user_id' => $client->id, 'endpoint_hash' => hash('sha256', 'e'), 'endpoint' => 'https://fcm.googleapis.com/fcm/send/e',
            'public_key' => 'k', 'auth_token' => 't', 'session_hash' => hash('sha256', 's')]);
        $this->mock(PushSender::class, function ($push) {
            $push->shouldReceive('configured')->andReturn(true);
            $push->shouldReceive('send')->andReturn(true);
        });
        ClientProfile::create(['user_id' => $client->id]);
        PlatformSetting::updateOrCreate(['key' => 'smart_ai.offered'], ['value' => '1']);

        $this->actingAs($client)->post('/api/v1/client/smart-ai/subscribe', [
            'paid_on' => now()->toDateString(), 'reference' => 'TXN-1', 'accept' => '1',
            'proof' => UploadedFile::fake()->image('receipt.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $message = $sent[0]->getOriginalMessage();
        $this->assertSame('boss@example.com', $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('TXN-1', $message->getTextBody());
        $this->assertSame('payment-receipt.jpg', $message->getAttachments()[0]->getFilename());
        $this->assertTrue(Notice::where('user_id', $admin->id)->exists());

        // The same payment shows in the admin portal, waiting, and counts once approved.
        $this->actingAs($admin)->getJson('/api/v1/admin/payments')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.type', 'smart_ai')->assertJsonPath('0.status', 'submitted')->assertJsonPath('0.payer', 'Test Person');
        $this->getJson('/api/v1/admin/dashboard')->assertJsonPath('payments_to_review', 1)->assertJsonPath('smart_ai_receipts_minor', 0);
        $id = $this->getJson('/api/v1/admin/payments')->json('0.id');
        $this->postJson("/api/v1/admin/smart-ai/$id/review", ['decision' => 'approve'])->assertOk();
        $this->getJson('/api/v1/admin/payments')->assertJsonPath('0.status', 'approved');

        // The trainee has no trainer, yet is still emailed and pushed about the decision.
        $last = collect(app('mailer')->getSymfonyTransport()->messages())->last()->getOriginalMessage();
        $this->assertSame('asha@example.com', $last->getTo()[0]->getAddress());
        $this->assertTrue(NoticeDelivery::where('user_id', $client->id)->where('channel', 'push')->exists());
        $this->getJson('/api/v1/admin/dashboard')->assertJsonPath('payments_to_review', 0)->assertJsonPath('smart_ai_receipts_minor', 100000);
        $this->actingAs($client)->getJson('/api/v1/admin/payments')->assertForbidden();
    }

    private function makeUser(string $role, string $email): User
    {
        $user = new User(['name' => 'Test Person', 'email' => $email, 'password' => 'password-1234']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user->fresh(); // picks up database defaults such as the active status
    }
}
