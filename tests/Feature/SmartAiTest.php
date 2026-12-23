<?php

namespace Tests\Feature;

use App\Models\ClientProfile;
use App\Models\Meal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SmartAiTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active', 'email_verified_at' => now()]);
        if ($role === 'client') {
            ClientProfile::create(['user_id' => $user->id]);
        }

        return $user;
    }

    public function test_trainee_can_download_the_payment_qr(): void
    {
        Storage::fake('local');
        $this->actingAs($this->person('super_admin'))->post('/api/v1/admin/smart-ai/settings', [
            'price_minor' => 100000, 'offered' => '1', 'qr' => UploadedFile::fake()->image('qr.png'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->actingAs($this->person('client'))->get('/api/v1/client/smart-ai/qr?download=1')
            ->assertOk()->assertDownload('nexis-payment-qr.png');
    }

    public function test_payment_needs_super_admin_approval_before_ai_opens(): void
    {
        Storage::fake('local');
        config(['providers.ai.key' => 'k', 'providers.ai.model' => 'm']);
        Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode([
            'title' => 'Starter plan', 'sections' => [['heading' => 'Day 1', 'items' => ['Squat 3 x 10']]], 'note' => 'Stop if it hurts.',
        ])]]]])]);
        [$client, $other, $admin] = [$this->person('client'), $this->person('client'), $this->person('super_admin')];
        $as = fn (User $u) => $this->actingAs($u->fresh());
        $pay = fn () => $this->post('/api/v1/client/smart-ai/subscribe', [
            'paid_on' => now()->toDateString(), 'accept' => '1', 'proof' => UploadedFile::fake()->image('paid.jpg'),
        ], ['Accept' => 'application/json']);

        $as($client);
        $pay()->assertStatus(409); // not offered yet
        $as($admin)->postJson('/api/v1/admin/smart-ai/settings', ['price_minor' => 100000, 'offered' => true])->assertStatus(422);
        $this->postJson('/api/v1/admin/smart-ai/settings', ['price_minor' => 100000, 'offered' => true, 'instructions' => 'eSewa 98'])->assertOk();
        $as($client)->postJson('/api/v1/admin/smart-ai/settings', [])->assertForbidden();
        $id = $pay()->assertCreated()->json('id');
        $pay()->assertStatus(409);
        $this->postJson('/api/v1/client/smart-ai/ask', ['type' => 'workout'])->assertForbidden();
        $this->postJson("/api/v1/admin/smart-ai/$id/review", ['decision' => 'approve'])->assertForbidden();
        Http::assertNothingSent();

        $as($admin)->postJson("/api/v1/admin/smart-ai/$id/review", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'active');
        $this->postJson("/api/v1/admin/smart-ai/$id/review", ['decision' => 'approve'])->assertStatus(409);

        $note = $as($client)->postJson('/api/v1/client/smart-ai/ask', ['type' => 'workout'])->assertCreated()->assertJsonPath('output.title', 'Starter plan')->json('id');
        $as($other)->deleteJson("/api/v1/client/smart-ai/notes/$note")->assertNotFound();
        $this->getJson('/api/v1/client/smart-ai')->assertOk()->assertJsonPath('active_until', null)->assertJsonCount(0, 'notes');
        $this->postJson('/api/v1/client/smart-ai/ask', ['type' => 'workout'])->assertForbidden();

        $as($admin)->postJson("/api/v1/admin/smart-ai/$id/review", ['decision' => 'end'])->assertOk();
        $as($client)->postJson('/api/v1/client/smart-ai/ask', ['type' => 'diet'])->assertForbidden();
        $this->assertSame(0, Meal::count());
    }
}
