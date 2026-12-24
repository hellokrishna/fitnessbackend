<?php

namespace Tests\Feature;

use App\Models\ClientProfile;
use App\Models\Invitation;
use App\Models\Notice;
use App\Models\PlatformPlan;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvitePortalTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $email): User
    {
        $user = new User(['name' => ucfirst($role).' '.$email, 'email' => $email, 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user->refresh();
    }

    private function trainer(): User
    {
        $user = $this->user('trainer', 'coach-'.uniqid().'@test.local');
        $trainer = TrainerProfile::create(['user_id' => $user->id, 'display_name' => 'Coach', 'review_state' => 'approved', 'commercial_state' => 'active']);
        $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(),
            'terms' => ['commission_bps' => 0, 'client_limit' => null, 'grace_days' => 0, 'billing_interval' => 'monthly']]);

        return $user->refresh();
    }

    private function client(string $email): User
    {
        $user = $this->user('client', $email);
        ClientProfile::create(['user_id' => $user->id]);

        return $user->refresh();
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user->fresh());
    }

    public function test_trainer_sees_sent_invitations_and_trainee_can_accept_from_the_portal(): void
    {
        $trainer = $this->trainer();
        $trainee = $this->client('invitee@test.local');
        $other = $this->client('other@test.local');

        $created = $this->as($trainer)->postJson('/api/v1/trainer/invitations', ['email' => 'invitee@test.local'])->assertOk();
        $id = $created->json('invitation.id');

        $this->as($trainer)->getJson('/api/v1/trainer/invitations')->assertOk()
            ->assertJsonPath('0.id', $id)
            ->assertJsonPath('0.email', 'invitee@test.local')
            ->assertJsonPath('0.status', 'pending');

        $this->assertTrue(Notice::where('user_id', $trainee->id)->where('title', 'Coach invited you to train')->exists());

        $this->as($trainee)->getJson('/api/v1/client/invitations')->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $id)
            ->assertJsonPath('0.trainer.display_name', 'Coach');

        $this->as($other)->getJson('/api/v1/client/invitations')->assertOk()->assertJsonCount(0);
        $this->as($other)->postJson("/api/v1/client/invitations/$id/accept", ['consent' => true])->assertNotFound();

        $this->as($trainee)->postJson("/api/v1/client/invitations/$id/accept", ['consent' => true])->assertSuccessful();
        $this->assertSame('active', Relationship::where('client_id', $trainee->client->id)->value('status'));
        $this->assertSame(1, Invitation::find($id)->uses);

        $this->as($trainee)->getJson('/api/v1/client/invitations')->assertOk()->assertJsonCount(0);
        $this->as($trainer)->getJson('/api/v1/trainer/invitations')->assertJsonPath('0.status', 'used');
    }

    public function test_trainer_can_approve_a_connection_request(): void
    {
        $trainer = $this->trainer();
        $trainee = $this->client('asker@test.local');

        $this->as($trainee)->postJson('/api/v1/client/connections', ['code' => $trainer->trainer->id, 'consent' => true])->assertCreated();
        $rel = Relationship::where('client_id', $trainee->client->id)->firstOrFail();
        $this->assertSame('requested', $rel->status);

        $this->as($trainer)->getJson('/api/v1/trainer/clients?status=requested')->assertOk()->assertJsonPath('data.0.id', $rel->id);
        $this->as($trainer)->postJson("/api/v1/trainer/requests/{$rel->id}", ['decision' => 'accept'])->assertOk();
        $this->assertSame('active', $rel->fresh()->status);
    }
}
