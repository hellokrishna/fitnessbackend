<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Account\AccountExport;
use App\Domain\Account\Notifier;
use App\Domain\Account\PushSender;
use App\Domain\Account\SmsSender;
use App\Domain\Account\Totp;
use App\Models\AccountSecurity;
use App\Models\ClosureRequest;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest;
use Laravel\Passkeys\Support\WebAuthn;

/** The signed-in user's own account. Nothing here accepts a user ID from the request. */
class AccountController extends Controller
{
    public function show(Request $request, Notifier $notifier, PushSender $push, SmsSender $sms)
    {
        $user = $request->user();
        $security = AccountSecurity::of($user->id);
        $prefs = $notifier->preferences($user);

        return [
            'email' => $user->email,
            'phone' => $user->phone,
            'phone_verified' => $user->phone && $security->verified_phone === $user->phone,
            'password_set' => $security->password_set,
            'google_linked' => (bool) $security->google_sub,
            'passkeys' => $user->role === 'super_admin' ? null
                : $user->passkeys()->latest()->get()->map->only(['id', 'name', 'created_at', 'last_used_at']),
            'mfa' => [
                'available' => in_array($user->role, ['trainer', 'super_admin']),
                'enabled' => (bool) $security->totp_confirmed_at,
                'recovery_codes_left' => count($security->recovery_codes ?? []),
            ],
            'providers' => ['google' => GoogleController::configured(), 'sms' => $sms->configured()],
            'preferences' => $prefs->only(['email', 'push', 'sms', 'quiet_start', 'quiet_end', 'timezone']),
            'channels' => [
                'email' => ['available' => Notifier::mailConfigured() && $notifier->featureOn($user, 'communication.email')],
                'push' => [
                    'available' => $push->configured() && $notifier->featureOn($user, 'notifications.push'),
                    'public_key' => $push->configured() ? config('providers.push.public_key') : null,
                ],
                'sms' => ['available' => $sms->configured() && $notifier->featureOn($user, 'notifications.sms')],
            ],
            'closure' => ClosureRequest::where('user_id', $user->id)->latest('id')->first()?->only(['status', 'reason', 'admin_note', 'created_at']),
        ];
    }

    // ---- sessions ----

    public function sessions(Request $request)
    {
        $current = $request->session()->getId();

        return DB::table(config('session.table', 'sessions'))->where('user_id', $request->user()->id)
            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->getTimestamp())
            ->orderByDesc('last_activity')->get()
            // The raw session ID is a credential, so only its hash leaves the server.
            ->map(fn ($s) => [
                'key' => hash('sha256', $s->id), 'ip' => $s->ip_address, 'user_agent' => Str::limit((string) $s->user_agent, 200),
                'last_active_at' => date('c', $s->last_activity), 'current' => $s->id === $current,
            ])->values();
    }

    public function revokeSession(Request $request, string $key)
    {
        $user = $request->user();
        $id = DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->pluck('id')
            ->first(fn ($id) => hash_equals(hash('sha256', $id), $key));
        abort_unless($id, 404);
        abort_if($id === $request->session()->getId(), 409, 'Use Sign out to end the session you are using.');
        $this->endSessions([$id]);
        Access::audit($user, 'account.session_revoked');

        return response()->noContent();
    }

    public function revokeOtherSessions(Request $request)
    {
        $user = $request->user();
        $this->endSessions(DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)
            ->where('id', '!=', $request->session()->getId())->pluck('id')->all());
        Access::audit($user, 'account.other_sessions_revoked');

        return response()->noContent();
    }

    private function endSessions(array $ids): void
    {
        DB::table(config('session.table', 'sessions'))->whereIn('id', $ids)->delete();
        PushSubscription::whereIn('session_hash', array_map(fn ($id) => hash('sha256', $id), $ids))->delete();
    }

    // ---- password ----

    /** Re-authentication before a sensitive change, limited per account. */
    private function confirmPassword(Request $request, string $field = 'password'): void
    {
        $user = $request->user();
        abort_unless(AccountSecurity::of($user->id)->password_set, 409,
            'Your account has no password yet. Use "Forgot password" to set one first.');
        $key = "reauth:{$user->id}";
        abort_if(RateLimiter::tooManyAttempts($key, 6), 429, 'Too many attempts. Wait a few minutes.');
        if (! Hash::check((string) $request->input($field), $user->password)) {
            RateLimiter::hit($key, 300);
            throw ValidationException::withMessages([$field => 'That password is not correct.']);
        }
        RateLimiter::clear($key);
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate(['current_password' => 'required|string', 'password' => ['required', 'confirmed', PasswordRule::min(10)]]);
        $this->confirmPassword($request, 'current_password');
        $user = $request->user();
        $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $this->revokeOtherSessions($request);
        Access::audit($user, 'account.password_changed');
        Access::notify($user->id, 'Your password was changed', null, essential: true);

        return ['message' => 'Password changed. Other devices have been signed out.'];
    }

    // ---- passkeys (fingerprint, face or device PIN) ----

    /** Adding a way to sign in needs the password, so an unattended session cannot add one. */
    public function passkeyOptions(Request $request, GenerateRegistrationOptions $generate)
    {
        $this->confirmPassword($request);
        abort_if($request->user()->passkeys()->count() >= 10, 422, 'Remove a passkey before adding another.');
        $options = $generate($request->user());
        $request->session()->put('passkey.registration_options', WebAuthn::toJson($options));

        return ['options' => WebAuthn::toBrowserArray($options)];
    }

    /** Only works with the options issued above, which the session hands out once. */
    public function savePasskey(PasskeyRegistrationRequest $request, StorePasskey $store)
    {
        $user = $request->user();
        $passkey = $store($user, $request->string('name')->toString(), $request->credential(), $request->registrationOptions());
        Access::audit($user, 'account.passkey_added');
        Access::notify($user->id, 'Biometric sign-in was added to your account', null, essential: true);

        return response()->json($passkey->only(['id', 'name']), 201);
    }

    public function deletePasskey(Request $request, string $id)
    {
        $user = $request->user();
        $user->passkeys()->findOrFail($id)->delete();
        Access::audit($user, 'account.passkey_removed');
        Access::notify($user->id, 'Biometric sign-in was removed from your account', null, essential: true);

        return response()->noContent();
    }

    // ---- authenticator app (TOTP) ----

    private function mfaUser(Request $request): User
    {
        $user = $request->user();
        abort_unless(in_array($user->role, ['trainer', 'super_admin']), 403, 'Authenticator sign-in is offered to trainers and administrators.');

        return $user;
    }

    public function mfaSetup(Request $request)
    {
        $user = $this->mfaUser($request);
        abort_if(Totp::enabled($user->id), 409, 'An authenticator is already set up.');
        $this->confirmPassword($request);
        $secret = Totp::secret();
        AccountSecurity::of($user->id)->update(['totp_secret' => $secret, 'totp_confirmed_at' => null, 'totp_last_step' => null]);

        return ['secret' => $secret, 'uri' => Totp::uri($secret, $user->email)];
    }

    public function mfaConfirm(Request $request)
    {
        $user = $this->mfaUser($request);
        $data = $request->validate(['code' => 'required|digits:6']);
        $security = AccountSecurity::of($user->id);
        abort_if($security->totp_confirmed_at, 409, 'An authenticator is already set up.');
        abort_unless($security->totp_secret, 409, 'Start the set-up again.');
        $step = Totp::match($security->totp_secret, $data['code']);
        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'That code is not correct. Check the time on your phone.']);
        }
        $codes = array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, 8));
        $security->update([
            'totp_confirmed_at' => now(), 'totp_last_step' => $step,
            'recovery_codes' => array_map(fn ($c) => hash('sha256', $c), $codes),
        ]);
        Access::audit($user, 'account.mfa_enabled');
        Access::notify($user->id, 'Authenticator sign-in was turned on', null, essential: true);

        return ['recovery_codes' => $codes];
    }

    public function mfaDisable(Request $request)
    {
        $user = $this->mfaUser($request);
        $data = $request->validate(['password' => 'required|string', 'code' => 'required|string|max:20']);
        $this->confirmPassword($request);
        if (! DB::transaction(fn () => Totp::consume($user->id, $data['code']))) {
            throw ValidationException::withMessages(['code' => 'That code is not correct.']);
        }
        AccountSecurity::of($user->id)->update(['totp_secret' => null, 'totp_confirmed_at' => null, 'totp_last_step' => null, 'recovery_codes' => null]);
        Access::audit($user, 'account.mfa_disabled');
        Access::notify($user->id, 'Authenticator sign-in was turned off', null, essential: true);

        return response()->noContent();
    }

    // ---- phone verification ----

    public function sendPhoneCode(Request $request, SmsSender $sms)
    {
        abort_unless($sms->configured(), 503, 'SMS is not available.');
        $request->merge(['phone' => \App\Models\User::normalizePhone($request->input('phone'))]);
        $data = $request->validate(['phone' => ['required', 'regex:/^\+[1-9]\d{7,14}$/']], ['phone.regex' => 'Enter your 10-digit mobile number.']);
        $user = $request->user();
        $key = "phone-verify:{$user->id}";
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, 'Too many codes requested. Try again later.');
        RateLimiter::hit($key, 3600);
        $code = (string) random_int(100000, 999999);
        Cache::put($key, ['phone' => $data['phone'], 'hash' => Hash::make($code), 'tries' => 0], now()->addMinutes(10));
        try {
            $sms->send($data['phone'], "Your Nexis verification code is $code. It expires in 10 minutes.");
        } catch (\Throwable $e) {
            report($e);
            abort(503, 'The text message could not be sent. Try again later.');
        }

        return ['message' => 'Code sent.'];
    }

    public function verifyPhone(Request $request)
    {
        $data = $request->validate(['code' => 'required|digits:6']);
        $user = $request->user();
        $key = "phone-verify:{$user->id}";
        $entry = Cache::get($key);
        abort_unless($entry && $entry['tries'] < 5, 422, 'The code has expired. Request a new one.');
        if (! Hash::check($data['code'], $entry['hash'])) {
            $entry['tries']++;
            Cache::put($key, $entry, now()->addMinutes(10));
            abort(422, 'Incorrect code.');
        }
        Cache::forget($key);

        DB::transaction(function () use ($user, $entry) {
            // Whoever proves control of a number owns it; an unverified copy elsewhere is cleared.
            foreach (User::where('phone', $entry['phone'])->whereKeyNot($user->id)->get() as $other) {
                abort_if(AccountSecurity::where('user_id', $other->id)->where('verified_phone', $entry['phone'])->exists(),
                    409, 'That number is already verified on another account.');
                $other->update(['phone' => null]);
            }
            $user->update(['phone' => $entry['phone']]);
            AccountSecurity::of($user->id)->update(['verified_phone' => $entry['phone']]);
        });
        Access::audit($user, 'account.phone_verified');

        return response()->noContent();
    }

    public function unlinkGoogle(Request $request)
    {
        $request->validate(['password' => 'required|string']);
        $this->confirmPassword($request);
        AccountSecurity::of($request->user()->id)->update(['google_sub' => null]);
        Access::audit($request->user(), 'account.google_unlinked');

        return response()->noContent();
    }

    // ---- notification preferences and push ----

    public function savePreferences(Request $request, Notifier $notifier)
    {
        $data = $request->validate([
            'email' => 'required|boolean', 'push' => 'required|boolean', 'sms' => 'required|boolean',
            'quiet_start' => 'nullable|required_with:quiet_end|date_format:H:i',
            'quiet_end' => 'nullable|required_with:quiet_start|date_format:H:i',
            'timezone' => 'required|timezone:all',
        ]);
        $data += ['quiet_start' => null, 'quiet_end' => null];
        NotificationPreference::updateOrCreate(['user_id' => $request->user()->id], $data);

        return $notifier->preferences($request->user())->only(array_keys($data));
    }

    public function subscribePush(Request $request, Notifier $notifier, PushSender $push)
    {
        abort_unless($push->configured() && $notifier->featureOn($request->user(), 'notifications.push'), 403, 'Push notifications are not available.');
        $data = $request->validate([
            'endpoint' => 'required|url|max:2000', 'keys.p256dh' => 'required|string|max:255', 'keys.auth' => 'required|string|max:255',
        ]);
        abort_unless(PushSender::allowedEndpoint($data['endpoint']), 422, 'That push service is not supported.');
        PushSubscription::updateOrCreate(['endpoint_hash' => hash('sha256', $data['endpoint'])], [
            'user_id' => $request->user()->id, 'endpoint' => $data['endpoint'], 'public_key' => $data['keys']['p256dh'],
            'auth_token' => $data['keys']['auth'], 'session_hash' => hash('sha256', $request->session()->getId()),
        ]);

        return response()->noContent();
    }

    /** Called on app start: a subscription left on this device by someone else is dropped. */
    public function syncPush(Request $request)
    {
        $data = $request->validate(['endpoint' => 'required|string|max:2000']);
        $subscription = PushSubscription::where('endpoint_hash', hash('sha256', $data['endpoint']))->first();
        if ($subscription && $subscription->user_id !== $request->user()->id) {
            $subscription->delete();
            $subscription = null;
        }
        $subscription?->update(['session_hash' => hash('sha256', $request->session()->getId())]);

        return ['subscribed' => (bool) $subscription];
    }

    public function unsubscribePush(Request $request)
    {
        $data = $request->validate(['endpoint' => 'required|string|max:2000']);
        PushSubscription::where('user_id', $request->user()->id)->where('endpoint_hash', hash('sha256', $data['endpoint']))->delete();

        return response()->noContent();
    }

    // ---- data export and closure ----

    public function export(Request $request, AccountExport $export)
    {
        $path = $export->zip($request->user());
        Access::audit($request->user(), 'account.exported');

        return response()->download($path, 'nexis-my-data-'.now()->format('Y-m-d').'.zip', [
            'Content-Type' => 'application/zip', 'Cache-Control' => 'no-store, private',
        ])->deleteFileAfterSend();
    }

    public function requestClosure(Request $request)
    {
        $user = $request->user();
        abort_if($user->role === 'super_admin', 403, 'Administrator accounts cannot be closed from here.');
        $data = $request->validate(['reason' => 'nullable|string|max:1000', 'password' => 'required|string']);
        $this->confirmPassword($request);
        abort_if(ClosureRequest::where('user_id', $user->id)->where('status', 'pending')->exists(), 409, 'You already have a pending request.');
        $closure = ClosureRequest::create(['user_id' => $user->id, 'reason' => $data['reason'] ?? null]);
        Access::audit($user, 'account.closure_requested', $closure);
        foreach (User::where('role', 'super_admin')->pluck('id') as $admin) {
            Access::notify($admin, 'An account closure was requested', '/admin/settings');
        }
        Access::notify($user->id, 'We received your account closure request', null, essential: true);

        return response()->json($closure, 201);
    }

    public function cancelClosure(Request $request)
    {
        $updated = ClosureRequest::where('user_id', $request->user()->id)->where('status', 'pending')->update(['status' => 'cancelled']);
        abort_unless($updated, 404);
        Access::audit($request->user(), 'account.closure_cancelled');

        return response()->noContent();
    }
}
