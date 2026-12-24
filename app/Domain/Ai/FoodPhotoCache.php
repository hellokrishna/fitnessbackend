<?php

namespace App\Domain\Ai;

use App\Models\AiConsent;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/** Cache only validated vision observations, never photos, edited meals, or authorization decisions. */
class FoodPhotoCache
{
    public function __construct(private Provider $provider) {}

    public function draft(string $clientId, string $purpose, string $system, array $data, string $image, callable $validate, callable $onUsage): array
    {
        if (! $this->provider->configured()) {
            throw new AiFailure('provider_not_configured', 'provider');
        }
        $started = microtime(true);
        $consent = $this->consent($clientId, $purpose);
        $ttl = max(0, min(86400, (int) config('ai.food_cache_ttl_seconds', 3600)));
        $key = 'ai:food-photo:v1:'.hash_hmac('sha256', json_encode([
            $clientId, $purpose, $consent, hash('sha256', $image), $system, $data,
            config('providers.ai.base_url'), $this->provider->visionModel(), config('ai.image_detail'),
            config('ai.food_max_output_tokens'), config('ai.reasoning_effort'), config('ai.max_tokens_field'),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));

        $refresh = function (?string $cacheKey) use ($system, $data, $image, $validate, $onUsage, $clientId, $purpose, $consent, $ttl) {
            $result = $this->provider->complete($system, $data, $image, $onUsage);
            SafetyGuard::check($result['data']);
            $output = $validate($result['data']);
            $this->ensureConsent($clientId, $purpose, $consent);
            if ($cacheKey !== null) {
                $this->write($cacheKey, $result, $ttl);
            }

            return $output;
        };
        if ($ttl === 0) {
            return $refresh(null);
        }

        $reuse = function (array $cached) use ($validate, $onUsage, $clientId, $purpose, $consent, $started) {
            SafetyGuard::check($cached['data']);
            // Recalculate against the current catalog and recheck access, just like a fresh photo.
            $output = $validate($cached['data']);
            $this->ensureConsent($clientId, $purpose, $consent);
            $onUsage(['model' => $cached['model'], 'tokens_in' => 0, 'tokens_out' => 0,
                'latency_ms' => (int) round((microtime(true) - $started) * 1000), 'cache_hit' => true]);

            return $output;
        };

        if ($cached = $this->read($key)) {
            return $reuse($cached);
        }

        // Shared Redis/database lock prevents simultaneous uploads from paying twice.
        // A cache outage falls back to one normal request, not a retry of a paid call.
        try {
            $lock = Cache::lock($key.':lock', max(120, (int) config('ai.timeout', 90) + 30));
            $acquired = $lock->get();
        } catch (Throwable) {
            return $refresh(null);
        }
        if (! $acquired) {
            if ($cached = $this->read($key)) {
                return $reuse($cached);
            }
            throw new AiFailure('photo_analysis_in_progress', 'provider', 'This photo is already being analyzed. Try again shortly.');
        }

        try {
            if ($cached = $this->read($key)) {
                return $reuse($cached);
            }

            return $refresh($key);
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // The lease expires even if the cache became unavailable.
            }
        }
    }

    private function consent(string $clientId, string $purpose): array
    {
        $consent = AiConsent::granted()->where('client_id', $clientId)->where('purpose', $purpose)->first();
        if (! $consent) {
            throw new AiFailure('consent_missing');
        }

        return [$consent->id, $consent->cache_epoch, $consent->getRawOriginal('granted_at'), $consent->getRawOriginal('updated_at')];
    }

    private function ensureConsent(string $clientId, string $purpose, array $expected): void
    {
        if ($this->consent($clientId, $purpose) !== $expected) {
            throw new AiFailure('consent_missing');
        }
    }

    private function read(string $key): ?array
    {
        try {
            $encrypted = Cache::get($key);
            $value = is_string($encrypted) ? json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR) : null;

            return is_array($value['data'] ?? null) && is_string($value['model'] ?? null) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function write(string $key, array $result, int $ttl): void
    {
        try {
            $raw = $result['data'];
            $observations = array_values(array_map(fn ($row) => Arr::only($row, [
                'n', 'name', 'g', 'portion', 'portion_description', 'k', 'kcal', 'pr', 'protein_g',
                'c', 'carbs_g', 'f', 'fat_g', 'q', 'confidence',
            ]), array_filter(array_slice($raw['candidates'], 0, 15), 'is_array')));
            $data = ['candidates' => $observations] + Arr::only($raw, ['note', 'uncertainty_note']);
            Cache::put($key, Crypt::encryptString(json_encode(['model' => $result['model'], 'data' => $data], JSON_THROW_ON_ERROR)), $ttl);
        } catch (Throwable) {
            // Returning the already validated draft is more important than a successful cache write.
        }
    }
}
