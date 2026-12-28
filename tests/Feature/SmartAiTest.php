<?php

namespace Tests\Feature;

use App\Domain\Ai\AiFailure;
use App\Domain\Ai\FoodMatch;
use App\Domain\Ai\FoodPhotoCache;
use App\Models\AiConsent;
use App\Models\ClientProfile;
use App\Models\Food;
use App\Models\Meal;
use App\Models\PlatformSetting;
use App\Models\SmartAiNote;
use App\Models\SmartAiSubscription;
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
        $client->forceFill(['created_at' => now()->subDays(31)])->save();
        $other->forceFill(['created_at' => now()->subDays(31)])->save();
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

    public function test_photo_estimates_use_catalog_values_and_require_review_before_meal_is_saved(): void
    {
        config(['ai.food_cache_ttl_seconds' => 3600]);
        config(['providers.ai.key' => 'test-key', 'providers.ai.model' => 'text-model', 'providers.ai.vision_model' => 'gpt-5.4-mini', 'providers.ai.base_url' => 'https://api.openai.com/v1']);
        $client = $this->person('client');
        $profile = ClientProfile::where('user_id', $client->id)->firstOrFail();
        $other = $this->person('client');
        $food = Food::create(['name' => 'Cooked red quinoa', 'owner_user_id' => null, 'status' => 'published',
            'serving_label' => '100 g', 'kcal' => 120, 'protein_g' => 4.4, 'carbs_g' => 21.3, 'fat_g' => 1.9]);
        $private = Food::create(['name' => 'Private food', 'owner_user_id' => $other->id, 'status' => 'published', 'serving_label' => '1 portion']);
        $output = ['candidates' => [
            ['n' => 'Red quinoa, cooked', 'g' => 150, 'portion' => 'small bowl', 'q' => 0.9, 'k' => 999, 'pr' => 6.6, 'c' => 32, 'f' => 2.9],
            ['n' => 'Mixed stew', 'food_id' => $private->id, 'g' => null, 'portion' => 'small bowl', 'q' => 0.5, 'k' => null],
            ['n' => 'Raw quinoa', 'g' => 100, 'portion' => 'small scoop', 'q' => 0.95, 'k' => 320, 'pr' => 10, 'c' => 60, 'f' => 4],
        ], 'note' => 'Portions are approximate.'];
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/chat/completions' => Http::response(['model' => 'gpt-5.5', 'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 280], 'choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($output)]]]])]);
        $upload = fn () => $this->post('/api/v1/client/smart-ai/food', ['photo' => UploadedFile::fake()->image('meal.jpg', 50, 50)], ['Accept' => 'application/json']);
        $this->actingAs($client);
        $upload()->assertForbidden();
        SmartAiSubscription::create(['client_id' => $profile->id, 'status' => 'active', 'amount_minor' => 100000, 'currency' => 'NPR', 'paid_on' => now()->toDateString(), 'proof_path' => 'test.jpg', 'starts_at' => now(), 'expires_at' => now()->addDays(30)]);
        $upload()->assertForbidden();
        Http::assertNothingSent();
        AiConsent::create(['client_id' => $profile->id, 'purpose' => 'smart_ai', 'granted_at' => now()]);
        $draft = $upload()->assertCreated()->assertJsonPath('output.candidates.0.name', 'Cooked red quinoa')->assertJsonPath('output.candidates.0.kcal', 180)->assertJsonPath('output.candidates.1.food_id', null)
            ->assertJsonPath('output.candidates.0.protein_g', 6.6)->assertJsonPath('output.candidates.0.carbs_g', 32)
            ->assertJsonPath('output.candidates.0.fat_g', 2.9)->assertJsonPath('output.candidates.2.food_id', null)
            ->assertJsonPath('output.candidates.2.kcal', 320)->assertJsonPath('tokens_in', 1200)->assertJsonPath('tokens_out', 280)->json();
        $this->assertSame(0, Meal::count());
        Http::assertSent(function ($request) use ($food, $private) {
            $data = $request['messages'][1]['content'][0]['text'];

            return $request['model'] === 'gpt-5.4-mini' && ! str_contains($data, $food->id) && ! str_contains($data, $private->id)
                && strlen($data) < 150 && $request['max_completion_tokens'] === 700 && $request['reasoning_effort'] === 'low'
                && ($request['messages'][1]['content'][1]['image_url']['detail'] ?? null) === 'low'
                && str_starts_with($request['messages'][1]['content'][1]['image_url']['url'], 'data:image/jpeg;base64,');
        });
        Http::assertSentCount(1);
        // Reuse only the photo observations. Changed catalog values must be recalculated on the next draft.
        $food->update(['kcal' => 130]);
        $upload()->assertCreated()->assertJsonPath('cache_hit', true)->assertJsonPath('tokens_in', 0)
            ->assertJsonPath('tokens_out', 0)->assertJsonPath('output.candidates.0.kcal', 195);
        Http::assertSentCount(1);
        $food->update(['kcal' => 120]);
        $this->getJson('/api/v1/client/smart-ai')->assertOk()->assertJsonPath("food_drafts.0.catalog.{$food->id}.serving_label", '100 g');
        $payload = ['meal_type' => 'lunch', 'eaten_on' => now()->toDateString(), 'output' => $draft['output']];
        $payload['output']['candidates'][0]['servings'] = 2;
        $payload['output']['candidates'][0]['kcal'] = 1;
        $url = '/api/v1/client/smart-ai/food/'.$draft['id'].'/approve';
        $this->actingAs($other)->postJson($url, $payload)->assertNotFound();
        $this->actingAs($client);
        $invalid = $payload;
        $invalid['output']['candidates'][0]['food_id'] = $private->id;
        $this->postJson($url, $invalid)->assertUnprocessable();
        $this->postJson($url, $payload)->assertSuccessful()->assertJsonPath('items.0.food_id', $food->id)->assertJsonPath('items.0.kcal', 240)->assertJsonPath('items.1.kcal', null);
        $this->assertSame(1, Meal::count());
        $this->postJson($url, $payload)->assertStatus(409);
    }

    public function test_photo_cache_is_scoped_expires_and_respects_consent_and_image_configuration(): void
    {
        config(['providers.ai.key' => 'test-key', 'providers.ai.model' => 'text-model', 'providers.ai.vision_model' => 'vision-model',
            'providers.ai.base_url' => 'https://ai.example.test/v1', 'ai.food_cache_ttl_seconds' => 60, 'ai.image_detail' => 'high']);
        $this->freezeTime();
        $owner = $this->person('client');
        $other = $this->person('client');
        foreach ([$owner, $other] as $user) {
            SmartAiSubscription::create(['client_id' => $user->client->id, 'status' => 'active', 'amount_minor' => 100000, 'currency' => 'NPR', 'paid_on' => now()->toDateString(), 'proof_path' => 'test.jpg', 'starts_at' => now(), 'expires_at' => now()->addDays(30)]);
            AiConsent::create(['client_id' => $user->client->id, 'purpose' => 'smart_ai', 'granted_at' => now()]);
        }
        $output = ['candidates' => [['n' => 'Pasta bake', 'g' => 150, 'k' => 250, 'pr' => 10, 'c' => 30, 'f' => 10, 'q' => 0.8]], 'note' => 'Recipe may vary'];
        Http::preventStrayRequests();
        Http::fake(['https://ai.example.test/v1/chat/completions' => function () use (&$output) {
            return Http::response(['model' => 'vision-model', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200], 'choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($output)]]]]);
        }]);
        $upload = fn (int $width = 50) => $this->post('/api/v1/client/smart-ai/food', ['photo' => UploadedFile::fake()->image('meal.jpg', $width, 50)], ['Accept' => 'application/json']);
        $this->actingAs($owner)->getJson('/api/v1/client/smart-ai')->assertOk();
        $upload()->assertCreated()->assertJsonPath('cache_hit', false);
        $upload()->assertCreated()->assertJsonPath('cache_hit', true);
        Http::assertSentCount(1);

        $this->actingAs($other);
        $upload()->assertCreated()->assertJsonPath('cache_hit', false);
        Http::assertSentCount(2);
        $this->actingAs($owner);
        $upload(51)->assertCreated()->assertJsonPath('cache_hit', false);
        Http::assertSentCount(3);

        config(['ai.image_detail' => 'low']);
        $upload()->assertCreated()->assertJsonPath('cache_hit', false);
        Http::assertSentCount(4);
        $consent = AiConsent::where('client_id', $owner->client->id)->where('purpose', 'smart_ai')->firstOrFail();
        $consent->update(['revoked_at' => now()]);
        $upload()->assertForbidden();
        Http::assertSentCount(4);
        // A regrant in the same second still starts a new cache generation.
        $consent->update(['granted_at' => now(), 'revoked_at' => null]);
        $upload()->assertCreated()->assertJsonPath('cache_hit', false);
        Http::assertSentCount(5);
        $this->travel(61)->seconds();
        $upload()->assertCreated()->assertJsonPath('cache_hit', false);
        Http::assertSentCount(6);

        // Invalid or non-food results are not retained in the cache.
        $valid = $output;
        $output = ['candidates' => [], 'note' => 'No food visible'];
        $upload(52)->assertUnprocessable();
        $upload(52)->assertUnprocessable();
        Http::assertSentCount(8);
        $output = $valid;
        $upload(52)->assertCreated()->assertJsonPath('cache_hit', false);
        $upload(52)->assertCreated()->assertJsonPath('cache_hit', true);
        Http::assertSentCount(9);

        $this->actingAs($this->person('super_admin'))->getJson('/api/v1/admin/ai/usage')->assertOk()
            ->assertJsonPath('smart_ai_food.cache_hits', 2);
    }

    public function test_concurrent_identical_photo_does_not_make_a_second_provider_request(): void
    {
        config(['providers.ai.key' => 'test-key', 'providers.ai.model' => 'vision-model', 'providers.ai.vision_model' => 'vision-model',
            'providers.ai.base_url' => 'https://ai.example.test/v1', 'ai.food_cache_ttl_seconds' => 3600]);
        $client = $this->person('client')->client;
        AiConsent::create(['client_id' => $client->id, 'purpose' => 'smart_ai', 'granted_at' => now()]);
        $service = app(FoodPhotoCache::class);
        $invoke = fn () => $service->draft($client->id, 'smart_ai', FoodMatch::instructions(), ['task' => 'meal photo'], 'identical-test-photo',
            fn ($raw) => FoodMatch::draft($raw, collect()), fn ($usage) => null);
        $calls = 0;
        Http::preventStrayRequests();
        Http::fake(['https://ai.example.test/v1/chat/completions' => function () use ($invoke, &$calls) {
            $this->assertSame(1, ++$calls);
            try {
                $invoke();
                $this->fail('The second concurrent request must not reach the provider.');
            } catch (AiFailure $failure) {
                $this->assertSame('photo_analysis_in_progress', $failure->errorCode);
            }

            return Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(['candidates' => [['n' => 'Rice dish', 'k' => 220, 'q' => 0.9]]])]]]]);
        }]);
        $first = $invoke();
        $this->assertEquals($first, $invoke());
        Http::assertSentCount(1);
    }

    public function test_new_trainee_gets_first_month_trial_with_photo_plan_and_progress_limits(): void
    {
        $this->freezeTime();
        config(['providers.ai.key' => 'k', 'providers.ai.model' => 'm']);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode([
            'title' => 'Progress', 'sections' => [['heading' => 'Activity', 'items' => ['Logged sessions']]], 'note' => 'Keep going.',
        ])]]]])]);
        $client = $this->person('client');
        AiConsent::create(['client_id' => $client->client->id, 'purpose' => 'smart_ai', 'granted_at' => now()]);

        $this->actingAs($client)->getJson('/api/v1/client/smart-ai')->assertOk()
            ->assertJsonPath('access', 'trial')->assertJsonPath('can_use', true)->assertJsonPath('active_until', null)
            ->assertJsonPath('quotas.photo.limit', 30)->assertJsonPath('quotas.plan.limit', 1)->assertJsonPath('quotas.progress.limit', 1)
            ->assertJsonPath('quotas.coach.limit', 0);
        $this->getJson('/api/v1/client/today')->assertOk()->assertJsonPath('fitness_workspace.access', 'trial')
            ->assertJsonPath('fitness_workspace.quotas.photo.remaining', 30);
        $this->postJson('/api/v1/client/smart-ai/ask', ['type' => 'coach', 'question' => 'How should I warm up?'])->assertForbidden();
        Http::assertNothingSent();
        $this->postJson('/api/v1/client/smart-ai/ask', ['type' => 'progress'])->assertCreated()->assertJsonPath('output.title', 'Progress');
        $this->postJson('/api/v1/client/smart-ai/ask', ['type' => 'progress'])->assertStatus(429)
            ->assertJsonPath('message', 'You have used this month\'s AI progress analysis.');
        SmartAiNote::create(['client_id' => $client->client->id, 'type' => 'schedule', 'status' => 'ready']);
        $this->postJson('/api/v1/client/smart-ai/ask', ['type' => 'workout'])->assertStatus(429)
            ->assertJsonPath('message', 'You have used this month\'s AI plan allowance.');
        Http::assertSentCount(1);
        $this->getJson('/api/v1/client/smart-ai')->assertOk()->assertJsonPath('quotas.progress.remaining', 0)
            ->assertJsonPath('quotas.plan.remaining', 0);
    }

    public function test_trial_photo_limit_blocks_the_thirty_first_scan_without_calling_the_provider(): void
    {
        config(['providers.ai.key' => 'k', 'providers.ai.model' => 'm']);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{}']]]])]);
        $client = $this->person('client');
        AiConsent::create(['client_id' => $client->client->id, 'purpose' => 'smart_ai', 'granted_at' => now()]);
        foreach (range(1, 30) as $i) {
            SmartAiNote::create(['client_id' => $client->client->id, 'type' => 'food', 'status' => 'ready']);
        }

        $this->actingAs($client)->post('/api/v1/client/smart-ai/food', [
            'photo' => UploadedFile::fake()->image('meal.jpg', 50, 50),
        ], ['Accept' => 'application/json'])->assertStatus(429)
            ->assertJsonPath('message', 'You have used all photo calorie scans for this month.');
        Http::assertNothingSent();
        $this->assertSame(30, SmartAiNote::where('client_id', $client->client->id)->count());
    }

    public function test_ai_tools_close_after_the_free_month_until_a_paid_plan_is_approved(): void
    {
        $this->freezeTime();
        config(['providers.ai.key' => 'k', 'providers.ai.model' => 'm']);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode([
            'title' => 'Starter plan', 'sections' => [['heading' => 'Day 1', 'items' => ['Squat']]], 'note' => 'Stop if it hurts.',
        ])]]]])]);
        $client = $this->person('client');
        AiConsent::create(['client_id' => $client->client->id, 'purpose' => 'smart_ai', 'granted_at' => now()]);
        $this->actingAs($client)->postJson('/api/v1/client/smart-ai/ask', ['type' => 'workout'])->assertCreated();

        $this->travel(31)->days();
        $this->getJson('/api/v1/client/smart-ai')->assertOk()->assertJsonPath('access', 'none')->assertJsonPath('can_use', false);
        $this->postJson('/api/v1/client/smart-ai/ask', ['type' => 'diet'])->assertForbidden()
            ->assertJsonPath('message', 'Your free Smart AI month has ended. Subscribe to continue.');
        Http::assertSentCount(1);

        SmartAiSubscription::create(['client_id' => $client->client->id, 'status' => 'active', 'amount_minor' => 100000, 'currency' => 'NPR',
            'paid_on' => now()->toDateString(), 'proof_path' => 'test.jpg', 'starts_at' => now(), 'expires_at' => now()->addDays(30)]);
        PlatformSetting::updateOrCreate(['key' => 'smart_ai.paid_plan_limit'], ['value' => '2']);
        $this->getJson('/api/v1/client/smart-ai')->assertOk()->assertJsonPath('access', 'paid')->assertJsonPath('quotas.plan.limit', 2)
            ->assertJsonPath('quotas.photo.limit', 90);
        $this->postJson('/api/v1/client/smart-ai/ask', ['type' => 'diet'])->assertCreated();
        Http::assertSentCount(2);
    }
}
