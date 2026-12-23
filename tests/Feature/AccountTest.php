<?php

namespace Tests\Feature;

use App\Domain\Access;
use App\Domain\Account\Notifier;
use App\Domain\Account\PushSender;
use App\Domain\Account\Totp;
use App\Models\AccountSecurity;
use App\Models\ClientProfile;
use App\Models\ClosureRequest;
use App\Models\Feature;
use App\Models\Message;
use App\Models\NoticeDelivery;
use App\Models\NotificationPreference;
use App\Models\PlatformPlan;
use App\Models\PushSubscription;
use App\Models\Relationship;
use App\Models\TrainerNote;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        // Behave like the web app, so the session cookie flow applies.
        $this->withHeader('Referer', 'http://localhost:3000');
        // Start every test with no external provider configured, whatever the local .env holds.
        config([
            'providers.sms.url' => null, 'providers.google.client_id' => null, 'providers.google.client_secret' => null,
            'providers.push.public_key' => null, 'providers.push.private_key' => null,
            'uploads.clamav_host' => null,
        ]);
    }

    private function user(string $role, array $extra = []): User
    {
        $user = new User($extra + ['name' => ucfirst($role).' Person', 'email' => uniqid().'@test.local', 'password' => 'long-password-123']);
        $user->role = $role;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }

    private function trainer(): User
    {
        $user = $this->user('trainer');
        $trainer = TrainerProfile::create(['user_id' => $user->id, 'display_name' => $user->name, 'review_state' => 'approved', 'commercial_state' => 'active']);
        $plan = PlatformPlan::create(['name' => 'Test', 'billing_interval' => 'monthly', 'price_minor' => 1000, 'commission_bps' => 0]);
        TrainerSubscription::create(['trainer_id' => $trainer->id, 'plan_id' => $plan->id, 'state' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(),
            'terms' => ['commission_bps' => 0, 'client_limit' => null, 'grace_days' => 0, 'billing_interval' => 'monthly']]);
        Feature::whereIn('key', require config_path('released/account.php'))->update(['released' => true, 'default_enabled' => true, 'global_enabled' => true]);

        return $user;
    }

    /** @return array{0: User, 1: ?Relationship} */
    private function client(?User $trainer = null, array $extra = []): array
    {
        $user = $this->user('client', $extra);
        $client = ClientProfile::create(['user_id' => $user->id]);
        $rel = $trainer ? Relationship::create(['trainer_id' => $trainer->trainer->id, 'client_id' => $client->id, 'status' => 'active', 'started_at' => now()]) : null;

        return [$user, $rel];
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->flush(); // a different person is a different browser

        return $this->actingAs($user->fresh());
    }

    private function guest(): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->flush(); // a different person is a different browser

        return $this;
    }

    private function login(User $user, string $password = 'long-password-123')
    {
        return $this->guest()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $password]);
    }

    public function test_totp_matches_the_rfc_vector(): void
    {
        // RFC 6238 appendix B, SHA-1 key "12345678901234567890" at T=59.
        $this->assertSame('287082', Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1));
    }

    public function test_trainer_enrols_totp_and_must_use_it_without_replay(): void
    {
        $trainer = $this->trainer();
        [$client] = $this->client();
        $this->as($client)->postJson('/api/v1/account/mfa/setup', ['password' => 'long-password-123'])->assertForbidden();
        $this->as($trainer)->postJson('/api/v1/account/mfa/setup', ['password' => 'wrong-password'])->assertStatus(422);

        $secret = $this->as($trainer)->postJson('/api/v1/account/mfa/setup', ['password' => 'long-password-123'])->assertOk()->json('secret');
        $codes = $this->as($trainer)->postJson('/api/v1/account/mfa/confirm', ['code' => Totp::code($secret)])->assertOk()->json('recovery_codes');
        $this->assertCount(8, $codes);
        $this->assertNotSame($secret, DB::table('account_securities')->where('user_id', $trainer->id)->value('totp_secret'), 'secret is encrypted');

        $challenge = $this->login($trainer)->assertOk()->assertJson(['mfa_required' => true, 'method' => 'totp'])->json('challenge');
        // The code used for enrolment cannot be replayed.
        $this->postJson('/api/v1/auth/mfa', ['challenge' => $challenge, 'code' => Totp::code($secret)])->assertStatus(422);
        $this->postJson('/api/v1/auth/mfa', ['challenge' => $challenge, 'code' => $codes[0]])->assertOk()->assertJson(['id' => $trainer->id]);

        $again = $this->login($trainer)->json('challenge');
        $this->postJson('/api/v1/auth/mfa', ['challenge' => $again, 'code' => $codes[0]])->assertStatus(422);
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/mfa', ['challenge' => $again, 'code' => Totp::code($secret)])->assertOk();

        $this->as($trainer)->postJson('/api/v1/account/mfa/disable', ['password' => 'long-password-123', 'code' => $codes[1]])->assertNoContent();
        $this->login($trainer)->assertOk()->assertJsonMissing(['mfa_required' => true]);
    }

    public function test_sessions_are_listed_and_revoked_only_by_their_owner(): void
    {
        [$a] = $this->client();
        [$b] = $this->client();
        foreach ([[$a, 'session-a'], [$b, 'session-b']] as [$user, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'Test',
                'payload' => '', 'last_activity' => time()]);
        }

        $rows = $this->as($a)->getJson('/api/v1/account/sessions', ['Referer' => 'http://localhost:3000'])->assertOk()->json();
        $this->assertSame([hash('sha256', 'session-a')], array_column($rows, 'key'));

        $this->as($a)->deleteJson('/api/v1/account/sessions/'.hash('sha256', 'session-b'), [], ['Referer' => 'http://localhost:3000'])->assertNotFound();
        $this->as($a)->deleteJson('/api/v1/account/sessions/'.hash('sha256', 'session-a'), [], ['Referer' => 'http://localhost:3000'])->assertNoContent();
        $this->assertDatabaseMissing('sessions', ['id' => 'session-a']);
        $this->assertDatabaseHas('sessions', ['id' => 'session-b']);
    }

    public function test_password_change_needs_the_current_password(): void
    {
        [$user] = $this->client();
        $headers = ['Referer' => 'http://localhost:3000'];
        $new = ['password' => 'another-password-456', 'password_confirmation' => 'another-password-456'];
        $this->as($user)->postJson('/api/v1/account/password', $new + ['current_password' => 'nope'], $headers)->assertStatus(422);
        $this->as($user)->postJson('/api/v1/account/password', $new + ['current_password' => 'long-password-123'], $headers)->assertOk();
        $this->login($user)->assertStatus(422);
        $this->login($user, 'another-password-456')->assertOk();
    }

    public function test_export_contains_only_own_data(): void
    {
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer, ['name' => 'Export Owner']);
        [, $otherRel] = $this->client($trainer, ['name' => 'Someone Else']);
        TrainerNote::create(['relationship_id' => $rel->id, 'body' => 'PRIVATE-TRAINER-NOTE', 'shared' => false]);
        TrainerNote::create(['relationship_id' => $rel->id, 'body' => 'SHARED-NOTE', 'shared' => true]);
        Message::create(['relationship_id' => $rel->id, 'sender_id' => $client->id, 'body' => 'MY-MESSAGE', 'client_key' => 'a']);
        Message::create(['relationship_id' => $otherRel->id, 'sender_id' => $trainer->id, 'body' => 'OTHER-CLIENT-MESSAGE', 'client_key' => 'b']);

        $response = $this->as($client)->get('/api/v1/account/export')->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $json = $zip->getFromName('data.json');
        $zip->close();

        $this->assertStringContainsString('MY-MESSAGE', $json);
        $this->assertStringContainsString('SHARED-NOTE', $json);
        foreach (['PRIVATE-TRAINER-NOTE', 'OTHER-CLIENT-MESSAGE', 'Someone Else', '$2y$', 'totp_secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_closure_request_is_handled_by_an_admin(): void
    {
        $trainer = $this->trainer();
        $admin = $this->user('super_admin');
        [$client, $rel] = $this->client($trainer);
        $email = $client->email;

        $this->as($client)->postJson('/api/v1/account/closure', ['password' => 'long-password-123', 'reason' => 'Moving'])->assertCreated();
        $this->as($client)->postJson('/api/v1/account/closure', ['password' => 'long-password-123'])->assertStatus(409);
        $id = ClosureRequest::sole()->id;
        $this->as($trainer)->postJson("/api/v1/admin/closure-requests/$id", ['decision' => 'approve'])->assertForbidden();
        $this->as($admin)->postJson("/api/v1/admin/closure-requests/$id", ['decision' => 'approve'])->assertOk();

        $this->assertSame('closed', $client->fresh()->status);
        $this->assertSame('ended', $rel->fresh()->status);
        $this->assertNotSame($email, $client->fresh()->email);
        $this->guest()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'long-password-123'])->assertStatus(422);
    }

    public function test_unconfigured_providers_are_reported_unavailable(): void
    {
        $this->getJson('/api/v1/auth/providers')->assertOk()->assertExactJson(['google' => false, 'phone' => false]);
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '+9779800000001'])->assertStatus(503);
        $this->get('/api/v1/auth/google/redirect')->assertNotFound();

        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        $this->as($client)->getJson('/api/v1/account')->assertOk()
            ->assertJsonPath('channels.push.available', false)->assertJsonPath('channels.sms.available', false);
    }

    public function test_phone_code_sign_in_is_limited_to_verified_numbers_and_rate_limited(): void
    {
        config(['providers.sms.url' => 'https://sms.test/send']);
        Http::fake(['sms.test/*' => Http::response(['ok' => true])]);
        [$user] = $this->client(null, ['phone' => '+9779800000001']);

        // Unverified number: same answer, no text sent.
        $this->guest()->postJson('/api/v1/auth/otp/request', ['phone' => '+9779800000001'])->assertOk();
        Http::assertNothingSent();

        AccountSecurity::create(['user_id' => $user->id, 'verified_phone' => '+9779800000001']);
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '9800000001'])->assertOk();
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '9800000001'])->assertStatus(429);
        $this->assertSame('+9779800000001', \App\Models\User::normalizePhone('977 980-0000001'));
        preg_match('/\b\d{6}\b/', Http::recorded()->last()[0]['message'], $m);
        $wrong = $m[0] === '000000' ? '111111' : '000000';
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => '+9779800000001', 'code' => $wrong])->assertStatus(422);
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => '+9779800000001', 'code' => $m[0]])->assertOk()->assertJson(['id' => $user->id]);
        $this->guest()->postJson('/api/v1/auth/otp/verify', ['phone' => '+9779800000001', 'code' => $m[0]])->assertStatus(422);

        $this->travel(6)->minutes();
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '+9779800000001'])->assertOk();
        $expired = Http::recorded()->last()[0]['message'];
        preg_match('/\b\d{6}\b/', $expired, $m);
        $this->travel(6)->minutes();
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => '+9779800000001', 'code' => $m[0]])->assertStatus(422);
    }

    private function google(array $profile, string $intent = 'login')
    {
        config(['providers.google.client_id' => 'id', 'providers.google.client_secret' => 'secret']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 't']),
            'openidconnect.googleapis.com/*' => Http::response($profile),
        ]);
        $this->guest();
        $location = $this->get("/api/v1/auth/google/redirect?intent=$intent&role=client")->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        return $this->get('/api/v1/auth/google/callback?code=abc&state='.$query['state']);
    }

    public function test_google_links_only_verified_identities(): void
    {
        [$verified] = $this->client(null, ['email' => 'owner@gmail.com']);
        [$unverified] = $this->client(null, ['email' => 'pending@gmail.com']);
        $unverified->forceFill(['email_verified_at' => null])->save();

        $this->google(['sub' => '1', 'email' => 'owner@gmail.com', 'email_verified' => false])->assertRedirectContains('google=unverified');
        $this->google(['sub' => '2', 'email' => 'pending@gmail.com', 'email_verified' => true])->assertRedirectContains('google=link_required');
        $this->assertDatabaseMissing('account_securities', ['google_sub' => '2']);

        $this->google(['sub' => '1', 'email' => 'owner@gmail.com', 'email_verified' => true])->assertRedirectContains('/client/today');
        $this->assertSame('1', AccountSecurity::of($verified->id)->google_sub);
        $this->assertSame($verified->id, auth('web')->id());

        $this->google(['sub' => '3', 'email' => 'new@gmail.com', 'email_verified' => true])->assertRedirectContains('google=no_account');
        $this->google(['sub' => '3', 'email' => 'new@gmail.com', 'email_verified' => true, 'name' => 'New'], 'signup')->assertRedirectContains('/client/today');
        $this->assertDatabaseHas('users', ['email' => 'new@gmail.com', 'role' => 'client']);

        $this->guest()->get('/api/v1/auth/google/callback?code=abc&state=forged')->assertRedirectContains('google=failed');
    }

    public function test_notices_are_delivered_once_with_quiet_hours_and_retry(): void
    {
        config(['providers.sms.url' => 'https://sms.test/send', 'providers.push.public_key' => 'pub', 'providers.push.private_key' => 'priv']);
        Http::fake(['sms.test/*' => Http::sequence()->push([], 500)->push([], 200)]);
        $pushed = [];
        $this->app->instance(PushSender::class, new class($pushed) extends PushSender
        {
            public function __construct(private array &$log) {}

            public function send(PushSubscription $subscription, array $payload, int $ttl = 86400): bool
            {
                $this->log[] = $payload;

                return true;
            }
        });
        $trainer = $this->trainer();
        [$client] = $this->client($trainer, ['phone' => '+9779800000002']);
        AccountSecurity::create(['user_id' => $client->id, 'verified_phone' => '+9779800000002']);
        PushSubscription::create(['user_id' => $client->id, 'endpoint_hash' => 'h', 'endpoint' => 'https://fcm.googleapis.com/x', 'public_key' => 'k', 'auth_token' => 'a']);
        NotificationPreference::create(['user_id' => $client->id, 'email' => true, 'push' => true, 'sms' => true, 'timezone' => 'UTC']);

        $this->travelTo(now()->startOfDay()->addHours(12));
        Access::notify($client->id, 'Appointment confirmed', '/client/calendar');
        Access::notify($client->id, 'Appointment confirmed', '/client/calendar');
        app(Notifier::class)->process();

        $this->assertSame(3, NoticeDelivery::count(), 'one delivery per channel despite the repeated event');
        $this->assertSame('sent', NoticeDelivery::where('channel', 'email')->value('status'));
        $this->assertCount(1, $pushed);
        $this->assertStringNotContainsString('Appointment', $pushed[0]['body']);
        $sms = NoticeDelivery::where('channel', 'sms')->first();
        $this->assertSame(['pending', 1], [$sms->status, $sms->attempts]);
        $this->travel(2)->minutes();
        app(Notifier::class)->process();
        $this->assertSame('sent', $sms->fresh()->status);

        // Quiet hours hold non-essential notices until they end.
        NotificationPreference::where('user_id', $client->id)->update(['quiet_start' => '00:00', 'quiet_end' => '23:00', 'sms' => false, 'push' => false]);
        Access::notify($client->id, 'New program published', '/client/today');
        app(Notifier::class)->process();
        $held = NoticeDelivery::latest('id')->first();
        $this->assertSame('pending', $held->status);
        $this->assertSame('23:00', $held->next_attempt_at->format('H:i'));
        $this->travelTo($held->next_attempt_at->addMinute());
        app(Notifier::class)->process();
        $this->assertSame('sent', $held->fresh()->status);

        // Switching the feature off stops new deliveries but keeps the in-app notice.
        Feature::where('key', 'communication.email')->update(['global_enabled' => false]);
        $before = NoticeDelivery::count();
        Access::notify($client->id, 'Another update');
        $this->assertSame($before, NoticeDelivery::count());
        $this->assertDatabaseHas('notices', ['title' => 'Another update']);
    }

    public function test_push_endpoints_are_restricted(): void
    {
        config(['providers.push.public_key' => 'pub', 'providers.push.private_key' => 'priv']);
        $trainer = $this->trainer();
        [$client] = $this->client($trainer);
        $keys = ['keys' => ['p256dh' => 'k', 'auth' => 'a']];
        $headers = ['Referer' => 'http://localhost:3000'];
        $this->as($client)->postJson('/api/v1/account/push', ['endpoint' => 'https://127.0.0.1/x'] + $keys, $headers)->assertStatus(422);
        $this->as($client)->postJson('/api/v1/account/push', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc'] + $keys, $headers)->assertNoContent();
    }

    public function test_chat_attachments_are_private_idempotent_and_checked(): void
    {
        Storage::fake('local');
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        [$stranger] = $this->client($trainer);
        $url = "/api/v1/relationships/{$rel->id}/attachments";
        $headers = ['Accept' => 'application/json'];
        $photo = fn () => UploadedFile::fake()->image('a.png');

        $first = $this->as($client)->post($url, ['file' => $photo(), 'client_key' => 'k1'], $headers)->assertCreated()->json();
        $this->as($client)->post($url, ['file' => $photo(), 'client_key' => 'k1'], $headers)->assertOk()->assertJson(['id' => $first['id']]);
        $this->assertSame(1, Message::count());
        $file = "/api/v1/chat-attachments/{$first['attachment']['id']}";
        $this->as($trainer)->get($file)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->as($stranger)->get($file, $headers)->assertNotFound();
        $this->as($this->trainer())->get($file, $headers)->assertNotFound();

        $script = UploadedFile::fake()->createWithContent('photo.jpg', '<!DOCTYPE html><html><script>alert(1)</script></html>');
        $this->as($client)->post($url, ['file' => $script, 'client_key' => 'k2'], $headers)->assertStatus(422);
        $exe = UploadedFile::fake()->createWithContent('run.exe', 'plain');
        $this->as($client)->post($url, ['file' => $exe, 'client_key' => 'k3'], $headers)->assertStatus(422);
    }

    public function test_configured_scanner_that_is_unreachable_fails_closed(): void
    {
        Storage::fake('local');
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        config(['uploads.clamav_host' => '127.0.0.1', 'uploads.clamav_port' => 1]);
        $this->as($client)->post("/api/v1/relationships/{$rel->id}/attachments",
            ['file' => UploadedFile::fake()->image('a.png'), 'client_key' => 'k'], ['Accept' => 'application/json'])->assertStatus(503);
        $this->assertSame(0, Message::count());
    }

    public function test_calls_ring_connect_and_end_only_for_the_two_people(): void
    {
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        [$stranger] = $this->client($trainer);
        $start = "/api/v1/relationships/{$rel->id}/calls";

        $id = $this->as($client)->postJson($start, ['mode' => 'video', 'offer' => 'v=0 offer'])->assertCreated()->json('id');
        $this->as($trainer)->postJson($start, ['mode' => 'voice', 'offer' => 'v=0'])->assertStatus(409);
        $this->as($client)->getJson('/api/v1/calls/incoming')->assertOk()->assertJson(['call' => null]);
        $this->as($trainer)->getJson('/api/v1/calls/incoming')->assertOk()->assertJsonPath('call.id', $id)->assertJsonPath('call.offer', 'v=0 offer');
        $this->as($stranger)->getJson('/api/v1/calls/incoming')->assertOk()->assertJson(['call' => null]);
        $this->as($stranger)->getJson("/api/v1/calls/$id")->assertNotFound();
        $this->as($stranger)->postJson("/api/v1/calls/$id/end")->assertNotFound();
        $this->as($client)->postJson("/api/v1/calls/$id/answer", ['answer' => 'v=0'])->assertForbidden();

        $this->as($trainer)->postJson("/api/v1/calls/$id/answer", ['answer' => 'v=0 answer'])->assertOk();
        $this->as($client)->getJson("/api/v1/calls/$id")->assertOk()->assertJson(['status' => 'active', 'answer' => 'v=0 answer']);
        $this->as($trainer)->postJson("/api/v1/calls/$id/end")->assertOk()->assertJson(['status' => 'ended']);
        $this->as($client)->getJson("/api/v1/calls/$id")->assertJson(['status' => 'ended', 'answer' => null]);

        // Nobody picks up: it stops ringing and leaves a missed-call notice.
        $missed = $this->as($trainer)->postJson($start, ['mode' => 'voice', 'offer' => 'v=0'])->assertCreated()->json('id');
        $this->travel(1)->minutes();
        $this->as($client)->getJson('/api/v1/calls/incoming')->assertJson(['call' => null]);
        $this->as($client)->postJson("/api/v1/calls/$missed/answer", ['answer' => 'v=0'])->assertStatus(409);
        $this->assertDatabaseHas('notices', ['user_id' => $client->id, 'title' => "Missed voice call from {$trainer->name}"]);

        Feature::where('key', 'communication.video_calls')->update(['global_enabled' => false]);
        $this->as($client)->postJson($start, ['mode' => 'video', 'offer' => 'v=0'])->assertForbidden();
    }

    public function test_a_call_rings_the_phone_of_the_other_person(): void
    {
        config(['providers.push.public_key' => 'pub', 'providers.push.private_key' => 'priv']);
        $pushed = new \ArrayObject;
        $this->app->instance(PushSender::class, new class($pushed) extends PushSender
        {
            public function __construct(private \ArrayObject $log) {}

            public function send(PushSubscription $subscription, array $payload, int $ttl = 86400): bool
            {
                $this->log[] = $payload + ['ttl' => $ttl, 'user' => $subscription->user_id];

                return true;
            }
        });
        $trainer = $this->trainer();
        [$client, $rel] = $this->client($trainer);
        PushSubscription::create(['user_id' => $trainer->id, 'endpoint_hash' => 'h', 'endpoint' => 'https://fcm.googleapis.com/x', 'public_key' => 'k', 'auth_token' => 'a']);

        $id = $this->as($client)->postJson("/api/v1/relationships/{$rel->id}/calls", ['mode' => 'video', 'offer' => 'v=0'])->assertCreated()->json('id');

        $this->assertCount(1, $pushed, 'one ring, and no ordinary notification on top of it');
        $this->assertSame(['call', $id, 'Incoming video call', 45, $trainer->id],
            [$pushed[0]['type'], $pushed[0]['callId'], $pushed[0]['title'], $pushed[0]['ttl'], $pushed[0]['user']]);
    }

    public function test_blocking_and_reporting(): void
    {
        $trainer = $this->trainer();
        $admin = $this->user('super_admin');
        [$client, $rel] = $this->client($trainer);
        [, $otherRel] = $this->client($trainer);
        $send = "/api/v1/relationships/{$rel->id}/messages";

        $this->as($client)->postJson("/api/v1/relationships/{$rel->id}/block")->assertNoContent();
        $this->as($trainer)->postJson($send, ['body' => 'Hi', 'client_key' => Str::random(8)])->assertForbidden();
        $this->as($trainer)->postJson("/api/v1/relationships/{$rel->id}/calls", ['mode' => 'voice', 'offer' => 'v=0'])->assertForbidden();
        $this->as($trainer)->deleteJson("/api/v1/relationships/{$rel->id}/block")->assertNoContent();
        $this->as($trainer)->postJson($send, ['body' => 'Hi', 'client_key' => 'x1'])->assertForbidden();
        $this->as($client)->deleteJson("/api/v1/relationships/{$rel->id}/block")->assertNoContent();
        $this->as($trainer)->postJson($send, ['body' => 'Hi', 'client_key' => 'x2'])->assertCreated();

        $this->as($client)->postJson("/api/v1/relationships/{$rel->id}/report", ['reason' => 'spam'])->assertCreated();
        $this->as($client)->postJson("/api/v1/relationships/{$otherRel->id}/report", ['reason' => 'spam'])->assertNotFound();
        $this->as($admin)->getJson('/api/v1/admin/abuse-reports')->assertOk()->assertJsonCount(1);
        $this->as($trainer)->getJson('/api/v1/admin/abuse-reports')->assertForbidden();
    }

    public function test_trainer_email_needs_a_real_mail_provider(): void
    {
        $trainer = $this->trainer();
        [, $rel] = $this->client($trainer);
        $body = ['subject' => 'Hello', 'message' => 'See you'];
        config(['mail.default' => 'log']);
        $this->as($trainer)->postJson("/api/v1/relationships/{$rel->id}/email", $body)->assertStatus(503);
        config(['mail.default' => 'array']);
        $this->as($trainer)->postJson("/api/v1/relationships/{$rel->id}/email", $body)->assertOk();
    }

    public function test_offline_logging_is_announced_to_an_entitled_client(): void
    {
        $trainer = $this->trainer();
        [$client] = $this->client($trainer);
        $this->as($client)->getJson('/api/v1/me')->assertOk()->assertJsonFragment(['workout.offline_logging']);
    }

    public function test_legal_pages_are_drafts_until_an_admin_publishes_a_new_version(): void
    {
        $admin = $this->user('super_admin');
        $this->getJson('/api/v1/public/legal/terms')->assertOk()->assertJson(['reviewed' => false, 'version' => 'draft-1']);
        $url = '/api/v1/admin/platform-settings/legal/terms';
        $this->as($admin)->postJson($url, ['body' => 'New text', 'version' => 'draft-1'])->assertStatus(422);
        $this->as($admin)->postJson($url, ['body' => 'New text', 'version' => '2027-01', 'reviewed' => true])->assertOk();
        $this->getJson('/api/v1/public/legal/terms')->assertJson(['body' => 'New text', 'version' => '2027-01', 'reviewed' => true]);
        $this->as($admin)->postJson('/api/v1/admin/platform-settings', ['support_email' => 'help@test.local'])->assertOk();
        $this->getJson('/api/v1/public/settings')->assertJson(['support_email' => 'help@test.local']);
    }
}
