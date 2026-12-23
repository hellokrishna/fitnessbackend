<?php

namespace Tests\Feature;

use App\Models\ClientProfile;
use App\Models\Notice;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrainerAlertTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_the_trainer_hears_about_shared_activity_once_a_day(): void
    {
        [$coach, $client] = $this->pair(share: true);

        $this->logMeal($client);
        $this->logMeal($client);

        $this->assertSame(['Ram logged their food'], Notice::where('user_id', $coach->id)->pluck('title')->all());
    }

    public function test_activity_the_trainee_does_not_share_stays_private(): void
    {
        [$coach, $client] = $this->pair(share: false);

        $this->logMeal($client);

        $this->assertSame(0, Notice::where('user_id', $coach->id)->count());
    }

    private function logMeal(User $client): void
    {
        $this->actingAs($client)->postJson('/api/v1/client/meals', ['eaten_on' => now()->toDateString(), 'meal_type' => 'lunch',
            'items' => [['name' => 'Momo', 'kcal' => 350]]])->assertCreated();
    }

    private function pair(bool $share): array
    {
        $coach = $this->user('trainer', 'Coach');
        $client = $this->user('client', 'Ram');
        $trainer = TrainerProfile::create(['user_id' => $coach->id, 'display_name' => 'Coach', 'review_state' => 'approved', 'commercial_state' => 'active']);
        $profile = ClientProfile::create(['user_id' => $client->id]);
        Relationship::create(['trainer_id' => $trainer->id, 'client_id' => $profile->id, 'status' => 'active', 'started_at' => now(), 'share_nutrition' => $share]);

        return [$coach, $client->fresh()];
    }

    private function user(string $role, string $name): User
    {
        $user = new User(['name' => $name, 'email' => uniqid().'@test.local', 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }
}
