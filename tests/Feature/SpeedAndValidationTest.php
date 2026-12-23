<?php

namespace Tests\Feature;

use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SpeedAndValidationTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function signUp(array $with = [])
    {
        return $this->withHeader('Referer', config('nexis.frontend_url'))->postJson('/api/v1/auth/register', $with + [
            'name' => 'Asha Rai', 'email' => 'asha@example.com', 'role' => 'trainer', 'accept_terms' => true,
            'password' => 'password-1234', 'password_confirmation' => 'password-1234',
        ]);
    }

    public function test_me_does_not_query_once_per_feature(): void
    {
        $this->signUp()->assertCreated();
        $user = User::where('email', 'asha@example.com')->firstOrFail();

        DB::enableQueryLog();
        $this->actingAs($user)->getJson('/api/v1/me')->assertOk();

        $this->assertLessThan(20, count(DB::getQueryLog()));
        $this->assertInstanceOf(TrainerProfile::class, $user->trainer);
    }

    public function test_sign_up_rejects_bad_input(): void
    {
        $this->signUp(['name' => '1'])->assertJsonValidationErrors('name');
        $this->signUp(['password_confirmation' => 'something-else'])->assertJsonValidationErrors('password');
        $this->signUp()->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->signUp(['email' => 'ASHA@Example.com'])->assertJsonValidationErrors('email');
    }
}
