<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        // Behind a reverse proxy, client IPs (used by rate limits) come from forwarded headers. Trust only known proxies.
        TrustProxies::at(config('app.trusted_proxies'));

        RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(10)->by($r->ip().'|'.strtolower((string) $r->input('email'))));
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(240)->by($r->user()?->id ?: $r->ip()));

        VerifyEmail::createUrlUsing(fn ($user) => config('nexis.frontend_url').URL::temporarySignedRoute(
            'verification.verify', now()->addHours(24), ['id' => $user->id, 'hash' => sha1($user->getEmailForVerification())], absolute: false,
        ));
        ResetPassword::createUrlUsing(fn ($user, string $token) => config('nexis.frontend_url')."/recover?token=$token&email=".urlencode($user->email));
    }
}
