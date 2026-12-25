<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Account\Legal;
use App\Domain\Points;
use App\Models\AccountSecurity;
use App\Models\ClientProfile;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Google sign-in using the OAuth 2.0 authorization code flow with state and PKCE. */
class GoogleController extends Controller
{
    public static function configured(): bool
    {
        return filled(config('providers.google.client_id')) && filled(config('providers.google.client_secret'));
    }

    private function redirectUri(): string
    {
        // Goes through the web app's /api proxy so the session cookie comes back with it.
        return config('nexis.frontend_url').'/api/v1/auth/google/callback';
    }

    private function back(string $path)
    {
        return redirect()->away(config('nexis.frontend_url').$path);
    }

    public function redirect(Request $request)
    {
        abort_unless(self::configured(), 404);
        $intent = in_array($request->query('intent'), ['login', 'signup', 'link'], true) ? $request->query('intent') : 'login';
        $user = Auth::guard('web')->user();
        abort_if($intent === 'link' && ! $user, 401, 'Sign in before linking Google.');
        $next = (string) $request->query('next');
        $state = Str::random(40);
        $verifier = Str::random(64);
        $request->session()->put('google_oauth', [
            'state' => $state, 'verifier' => $verifier, 'intent' => $intent, 'user' => $user?->id,
            'role' => in_array($request->query('role'), ['trainer', 'client'], true) ? $request->query('role') : null,
            'ref' => is_string($ref = $request->query('ref')) && preg_match('/^[A-Za-z0-9]{3,20}$/', $ref) ? Str::upper($ref) : null,
            // Only same-site paths are followed.
            'next' => preg_match('#^/(?![/\\\\])[\w\-./?=&]*$#', $next) ? $next : null,
        ]);

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('providers.google.client_id'), 'redirect_uri' => $this->redirectUri(), 'response_type' => 'code',
            'scope' => 'openid email profile', 'state' => $state, 'prompt' => 'select_account',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
        ]));
    }

    public function callback(Request $request, AuthController $auth)
    {
        abort_unless(self::configured(), 404);
        $saved = $request->session()->pull('google_oauth');
        if (! $saved || ! hash_equals($saved['state'], (string) $request->query('state')) || ! $request->query('code')) {
            return $this->back('/login?google=failed');
        }
        try {
            $token = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', [
                'code' => $request->query('code'), 'client_id' => config('providers.google.client_id'),
                'client_secret' => config('providers.google.client_secret'), 'redirect_uri' => $this->redirectUri(),
                'grant_type' => 'authorization_code', 'code_verifier' => $saved['verifier'],
            ])->throw()->json('access_token');
            // Fetched directly from Google over TLS with the token just issued to this server.
            $profile = Http::withToken($token)->timeout(10)->get('https://openidconnect.googleapis.com/v1/userinfo')->throw()->json();
        } catch (\Throwable $e) {
            report($e);

            return $this->back('/login?google=failed');
        }
        $sub = (string) ($profile['sub'] ?? '');
        $email = Str::lower((string) ($profile['email'] ?? ''));
        if ($sub === '' || $email === '' || ! filter_var($profile['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return $this->back('/login?google=unverified');
        }
        $linked = AccountSecurity::where('google_sub', $sub)->first();

        if ($saved['intent'] === 'link') {
            $user = Auth::guard('web')->user();
            if (! $user || $user->id !== $saved['user']) {
                return $this->back('/login?google=failed');
            }
            $base = $user->role === 'super_admin' ? '/admin' : "/{$user->role}";
            if ($linked && $linked->user_id !== $user->id) {
                return $this->back("$base/account?google=in_use");
            }
            AccountSecurity::of($user->id)->update(['google_sub' => $sub]);
            Access::audit($user, 'account.google_linked');
            Access::notify($user->id, 'Google sign-in was linked to your account', null, essential: true);

            return $this->back("$base/account?google=linked");
        }

        $user = $linked ? User::find($linked->user_id) : User::where('email', $email)->first();

        if ($user && ! $linked) {
            // Never merge on an unverified local address, and only trust Google as the owner of its own domains.
            $authoritative = Str::endsWith($email, '@gmail.com') || ! empty($profile['hd']);
            if (! $user->hasVerifiedEmail() || ! $authoritative || AccountSecurity::of($user->id)->google_sub) {
                return $this->back('/login?google=link_required');
            }
            AccountSecurity::of($user->id)->update(['google_sub' => $sub]);
            Access::audit($user, 'account.google_linked');
            Access::notify($user->id, 'Google sign-in was linked to your account', null, essential: true);
        }

        if (! $user) {
            if ($saved['intent'] !== 'signup' || ! $saved['role']) {
                return $this->back('/signup?google=no_account');
            }
            $user = $this->create($saved['role'], $email, (string) ($profile['name'] ?? Str::before($email, '@')), $sub, $saved['ref'] ?? null);
            if ($user->role === 'trainer') {
                Access::notifyAdmins("New trainer signed up: {$user->name}", "/admin/trainers/{$user->trainer->id}");
            }
        }

        try {
            $result = $auth->completeLogin($request, $user);
        } catch (HttpException) {
            return $this->back('/login?google=inactive');
        }
        $next = $saved['next'] ? '&next='.urlencode($saved['next']) : '';
        if (! empty($result['mfa_required'])) {
            return $this->back("/login?challenge={$result['challenge']}&method={$result['method']}$next");
        }

        return $this->back($saved['next'] ?: match ($user->role) {
            'super_admin' => '/admin/dashboard', 'trainer' => '/trainer/dashboard', default => '/client/today',
        });
    }

    private function create(string $role, string $email, string $name, string $sub, ?string $ref = null): User
    {
        return DB::transaction(function () use ($role, $email, $name, $sub, $ref) {
            $user = new User(['name' => Str::limit($name, 100, ''), 'email' => $email, 'password' => Str::random(48)]);
            $user->role = $role; // only trainer or client can reach here
            $user->email_verified_at = now();
            $user->save();
            if ($role === 'trainer') {
                Points::linkTrainer(TrainerProfile::create(['user_id' => $user->id, 'display_name' => $user->name]), $ref);
            } else {
                Points::linkClient(ClientProfile::create(['user_id' => $user->id]), $ref);
            }
            AccountSecurity::create([
                'user_id' => $user->id, 'google_sub' => $sub, 'password_set' => false,
                'terms_version' => Legal::document('terms')['version'], 'privacy_version' => Legal::document('privacy')['version'],
            ]);

            return $user;
        });
    }
}
