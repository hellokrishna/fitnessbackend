<?php

namespace App\Domain\Account;

use App\Domain\Access;
use App\Domain\Points;
use App\Http\Controllers\AuthController;
use App\Models\AccountSecurity;
use App\Models\ClientProfile;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Shared sign-in with the Nexis Fitness shop. The bridge secret never leaves the two servers. */
class NexisMarket
{
    public static function configured(): bool
    {
        return filled(config('nexis.market_api')) && filled(config('nexis.bridge_secret'));
    }

    /** @return array<string, mixed> */
    public static function redeem(string $code): array
    {
        abort_unless(self::configured(), 503, 'Nexis Fitness sign-in is not configured yet.');

        $response = Http::connectTimeout(3)
            ->timeout(8)
            ->acceptJson()
            ->withHeaders(['X-Nexis-Bridge' => config('nexis.bridge_secret')])
            ->post(rtrim((string) config('nexis.market_api'), '/').'/api/v1/training/bridge/redeem', ['code' => $code]);

        abort_unless($response->successful(), 422, $response->json('message') ?: 'This sign-in link has expired. Start again from Nexis Fitness.');

        return $response->json();
    }

    /** @return array<string, mixed>|null */
    public static function credentials(string $email, string $password): ?array
    {
        if (! self::configured()) {
            return null;
        }

        try {
            $response = Http::connectTimeout(3)
                ->timeout(8)
                ->acceptJson()
                ->withHeaders(['X-Nexis-Bridge' => config('nexis.bridge_secret')])
                ->post(rtrim((string) config('nexis.market_api'), '/').'/api/v1/training/bridge/login', [
                    'email' => $email,
                    'password' => $password,
                ]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return $response->successful() ? $response->json() : null;
    }

    /**
     * @param  array<string, mixed>  $account
     * @return array<string, mixed>
     */
    public static function enter(Request $request, array $account, AuthController $auth, ?string $password = null, ?string $intent = null): array
    {
        $email = Str::lower((string) ($account['email'] ?? ''));
        abort_unless($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL), 422, 'Nexis Fitness did not return a usable account.');

        $user = User::where('email', $email)->first();
        abort_if($user && $user->role === 'super_admin', 403, 'Sign in with your password.');
        abort_if($user && in_array($user->status, ['suspended', 'closed'], true), 403, 'This account is not active.');

        if (! $user) {
            $user = self::create($account, $password, $intent === 'trainer' ? 'trainer' : 'client');
        } else {
            self::sync($user, $account, $password);
        }

        $payload = $auth->completeLogin($request, $user->fresh());
        $next = self::safeNext($account['next'] ?? null);
        if ($next && empty($payload['mfa_required'])) {
            $payload['next'] = $next;
        }

        return $payload;
    }

    /** @param  array<string, mixed>  $account */
    private static function create(array $account, ?string $password, string $role): User
    {
        $hash = (string) ($account['password_hash'] ?? '');
        if ($password === null && ! Hash::isHashed($hash)) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match an active account.']);
        }

        return DB::transaction(function () use ($account, $password, $role, $hash) {
            $user = new User([
                'name' => Str::limit((string) ($account['name'] ?? 'Nexis member'), 100, ''),
                'email' => Str::lower((string) $account['email']),
                'password' => $password ?? $hash,
            ]);
            $user->role = $role;
            if (! empty($account['email_verified'])) {
                $user->email_verified_at = now();
            }
            self::maybePhone($user, $account['phone'] ?? null);
            $user->save();

            if ($role === 'trainer') {
                $profile = TrainerProfile::create(['user_id' => $user->id, 'display_name' => $user->name]);
                Points::linkTrainer($profile, null);
                Access::notifyAdmins("New trainer signed up: {$user->name}", "/admin/trainers/{$profile->id}");
            } else {
                $profile = ClientProfile::create(['user_id' => $user->id]);
                Points::linkClient($profile, null);
            }

            AccountSecurity::create([
                'user_id' => $user->id,
                'password_set' => true,
                'terms_version' => Legal::document('terms')['version'],
                'privacy_version' => Legal::document('privacy')['version'],
            ]);

            return $user;
        });
    }

    /** @param  array<string, mixed>  $account */
    private static function sync(User $user, array $account, ?string $password): void
    {
        if ($password !== null) {
            $user->password = $password;
        } elseif (Hash::isHashed((string) ($account['password_hash'] ?? '')) && ! $user->password) {
            $user->password = $account['password_hash'];
        }
        if (! empty($account['email_verified']) && ! $user->hasVerifiedEmail()) {
            $user->email_verified_at = now();
        }
        if (! $user->phone) {
            self::maybePhone($user, $account['phone'] ?? null);
        }
        $user->save();
        AccountSecurity::of($user->id);
    }

    private static function maybePhone(User $user, mixed $phone): void
    {
        $normal = User::normalizePhone($phone);
        if (! is_string($normal) || ! preg_match('/^\+[1-9]\d{7,14}$/', $normal)) {
            return;
        }
        if (User::where('phone', $normal)->when($user->id, fn ($q) => $q->where('id', '!=', $user->id))->exists()) {
            return;
        }
        $user->phone = $normal;
    }

    public static function safeNext(mixed $next): ?string
    {
        if (! is_string($next) || $next === '') {
            return null;
        }

        return preg_match('#^/(?![/\\\\])[\w\-./?=&%]*$#', $next) ? $next : null;
    }
}
