<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Passkeys\Passkeys;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The app exposes its own passkey endpoints, with its own sign-in and re-authentication rules.
        Passkeys::ignoreRoutes();
    }

    public function boot(): void
    {
        // Behind a reverse proxy, client IPs (used by rate limits) come from forwarded headers. Trust only known proxies.
        TrustProxies::at(config('app.trusted_proxies'));

        RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(10)->by($r->ip().'|'.strtolower((string) $r->input('email'))));
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(240)->by($r->user()?->id ?: $r->ip()));

        // Log time and route templates only, never SQL, bindings, private data or request URLs.
        $threshold = config('database.slow_request_threshold_ms', 0);
        if ($threshold > 0 && ! app()->runningInConsole()) {
            DB::whenQueryingForLongerThan($threshold, function (Connection $connection) {
                if ($route = request()->route()) {
                    Log::warning('Slow request database time', [
                        'route' => $route->uri(),
                        'database_ms' => round($connection->totalQueryDuration(), 1),
                    ]);
                }
            });
        }

        VerifyEmail::createUrlUsing(fn ($user) => config('nexis.frontend_url').URL::temporarySignedRoute(
            'verification.verify', now()->addHours(24), ['id' => $user->id, 'hash' => sha1($user->getEmailForVerification())], absolute: false,
        ));
        VerifyEmail::toMailUsing(fn ($user, string $url) => (new MailMessage)
            ->subject('Verify your Nexis email address')
            ->greeting("Hello {$user->name},")
            ->line($user->role === 'trainer'
                ? 'Verify your email address so you can submit your trainer profile for review.'
                : 'Verify your email address so you can connect with your trainer.')
            ->action('Verify email address', $url)
            ->line('This link works for 24 hours. If you did not create a Nexis account, you can ignore this email.'));
        $resetUrl = fn ($user, string $token) => config('nexis.frontend_url')."/recover?token=$token&email=".urlencode($user->email);
        ResetPassword::createUrlUsing($resetUrl);
        ResetPassword::toMailUsing(fn ($user, string $token) => (new MailMessage)
            ->subject('Reset your Nexis password')
            ->greeting("Hello {$user->name},")
            ->line('We received a request to reset the password for your '.($user->role === 'trainer' ? 'trainer' : 'trainee').' account.')
            ->action('Choose a new password', $resetUrl($user, $token))
            ->line('This link works once and expires in '.config('auth.passwords.users.expire').' minutes.')
            ->line('If you did not ask for this, ignore this email. Your password stays the same.'));
    }
}
