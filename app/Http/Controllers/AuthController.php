<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Account\Legal;
use App\Domain\Account\NexisMarket;
use App\Domain\Account\Totp;
use App\Domain\Commissions;
use App\Domain\Entitlements\FeatureEvaluator;
use App\Domain\Points;
use App\Models\AccountSecurity;
use App\Models\ClientProfile;
use App\Models\Notice;
use App\Models\PushSubscription;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;
use Laravel\Passkeys\Support\WebAuthn;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        // Lowercased before validating, so "unique" compares the address that will actually be stored.
        $request->merge([
            'phone' => User::normalizePhone($request->input('phone')),
            'email' => is_string($email = $request->input('email')) ? Str::lower($email) : $email,
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100', 'regex:/\pL/u'],
            'email' => 'required|email|max:190|unique:users',
            'phone' => ['nullable', 'regex:/^\+[1-9]\d{7,14}$/', 'unique:users'],
            'password' => ['required', 'confirmed', PasswordRule::min(10)],
            'role' => 'required|in:trainer,client', // public signup can never create a Super Admin
            'accept_terms' => 'accepted',
            'ref' => 'nullable|string|max:20', // another trainer's invitation code
        ], [
            'phone.regex' => 'Enter your 10-digit mobile number.',
            'name.min' => 'Enter your full name.',
            'name.regex' => 'Enter your full name.',
            'email.unique' => 'An account already uses this email. Sign in or reset your password.',
            'password.confirmed' => 'The two passwords do not match.',
        ]);

        $user = DB::transaction(function () use ($data) {
            $user = new User(['name' => $data['name'], 'email' => Str::lower($data['email']), 'phone' => $data['phone'] ?? null, 'password' => $data['password']]);
            $user->role = $data['role'];
            $user->save();
            if ($user->role === 'trainer') {
                $profile = TrainerProfile::create(['user_id' => $user->id, 'display_name' => $user->name]);
                Points::linkTrainer($profile, $data['ref'] ?? null); // an unknown code never blocks sign-up
            } else {
                $profile = ClientProfile::create(['user_id' => $user->id]);
                Points::linkClient($profile, $data['ref'] ?? null);
            }
            AccountSecurity::create([
                'user_id' => $user->id, 'terms_version' => Legal::document('terms')['version'], 'privacy_version' => Legal::document('privacy')['version'],
            ]);

            return $user;
        });

        // Sent after the response, so sign-up does not wait for the mail server. A mail outage must not
        // fail sign-up either: the user can resend from the app.
        defer(fn () => rescue(fn () => event(new Registered($user))));
        if ($user->role === 'trainer') {
            Access::notifyAdmins("New trainer signed up: {$user->name}", "/admin/trainers/{$user->trainer->id}");
        }
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json($this->payload($user->fresh()), 201);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'role' => 'nullable|in:trainer,client',
        ]);
        $user = User::where('email', Str::lower($data['email']))->first();
        if ($user && Hash::check($data['password'], $user->password) && ! in_array($user->status, ['suspended', 'closed'])) {
            return response()->json($this->completeLogin($request, $user));
        }

        $market = NexisMarket::credentials($data['email'], $data['password']);
        if ($market) {
            return response()->json(NexisMarket::enter($request, $market, $this, $data['password'], $data['role'] ?? 'client'));
        }

        throw ValidationException::withMessages(['email' => 'These credentials do not match an active account.']);
    }

    /**
     * The single way into a session after the first factor (password, Google or phone code).
     * Super Admins and anyone with an authenticator enrolled must pass a second factor first.
     */
    public function completeLogin(Request $request, User $user): array
    {
        abort_if(in_array($user->status, ['suspended', 'closed']), 403, 'This account is not active.');
        $totp = Totp::enabled($user->id);
        if (! $totp && $user->role !== 'super_admin') {
            return $this->signIn($request, $user);
        }

        $challenge = Str::random(40);
        $entry = ['user' => $user->id, 'method' => $totp ? 'totp' : 'email', 'tries' => 0];
        if (! $totp) {
            $code = (string) random_int(100000, 999999);
            $entry['hash'] = Hash::make($code);
            try {
                Mail::raw("Your Nexis admin sign-in code is $code. It expires in 10 minutes.", fn ($m) => $m->to($user->email)->subject('Nexis sign-in code'));
            } catch (\Throwable $e) {
                report($e);
                abort(503, 'The sign-in code could not be sent. Try again later.');
            }
        }
        Cache::put("mfa:$challenge", $entry, now()->addMinutes(10));

        return ['mfa_required' => true, 'challenge' => $challenge, 'method' => $entry['method']];
    }

    public function mfa(Request $request)
    {
        $data = $request->validate(['challenge' => 'required|string|max:64', 'code' => 'required|string|max:20']);
        $key = "mfa:{$data['challenge']}";
        $entry = Cache::get($key);
        abort_unless($entry && $entry['tries'] < 5, 422, 'The code has expired. Sign in again.');
        $valid = $entry['method'] === 'totp'
            ? DB::transaction(fn () => Totp::consume($entry['user'], $data['code']))
            : Hash::check($data['code'], $entry['hash']);
        if (! $valid) {
            $entry['tries']++;
            Cache::put($key, $entry, now()->addMinutes(10));
            abort(422, 'Incorrect code.');
        }
        Cache::forget($key);
        $user = User::findOrFail($entry['user']);
        abort_if(in_array($user->status, ['suspended', 'closed']), 403, 'This account is not active.');

        return response()->json($this->signIn($request, $user));
    }

    private function signIn(Request $request, User $user): array
    {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return $this->payload($user);
    }

    // ---- passkeys (fingerprint, face or device PIN) ----

    public function passkeyOptions(Request $request, GenerateVerificationOptions $generate)
    {
        $options = $generate();
        $request->session()->put('passkey.verification_options', WebAuthn::toJson($options));

        return ['options' => WebAuthn::toBrowserArray($options)];
    }

    /** The device checks the person's biometric or PIN and holds the key, so this counts as both factors. */
    public function passkeyLogin(PasskeyVerificationRequest $request, VerifyPasskey $verify)
    {
        $user = $verify($request->credential(), $request->verificationOptions())->user;
        abort_if(in_array($user->status, ['suspended', 'closed']), 403, 'This account is not active.');
        abort_unless(in_array($user->role, ['trainer', 'client']), 403, 'Sign in with your password.');

        return response()->json($this->signIn($request, $user));
    }

    public function logout(Request $request)
    {
        // Push notifications for this account must stop on a device once it signs out.
        PushSubscription::where('session_hash', hash('sha256', $request->session()->getId()))->delete();
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function me(Request $request)
    {
        return $this->payload($request->user());
    }

    public function verify(Request $request, string $id, string $hash)
    {
        // People open this from their inbox, so a stale link goes back to the app instead of an error page.
        $user = $request->hasValidSignature(false) ? User::find($id) : null;
        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return redirect(config('nexis.frontend_url').'/login?verify=expired');
        }
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }
        Points::joined($user->fresh());

        return redirect(config('nexis.frontend_url').'/login?verified=1');
    }

    public function resend(Request $request)
    {
        if (! $request->user()->hasVerifiedEmail()) {
            try {
                $request->user()->sendEmailVerificationNotification();
            } catch (\Throwable $e) {
                report($e);
                abort(503, 'The verification email could not be sent. Try again later.');
            }
        }

        return response()->noContent();
    }

    public function forgot(Request $request)
    {
        $request->validate(['email' => 'required|email']);
        // Sent after the response: neither a send error nor the time it takes may differ
        // between existing and unknown addresses.
        $email = Str::lower($request->email);
        defer(fn () => rescue(fn () => Password::sendResetLink(['email' => $email])));

        return ['message' => 'If that account exists, a reset link has been sent.'];
    }

    public function reset(Request $request)
    {
        $data = $request->validate(['token' => 'required', 'email' => 'required|email', 'password' => ['required', 'confirmed', PasswordRule::min(10)]]);
        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            // Opening the emailed link proves the address belongs to them.
            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
            }
            Points::joined($user->fresh());
            DB::table('sessions')->where('user_id', $user->id)->delete();
            PushSubscription::where('user_id', $user->id)->delete();
            // A reset is how someone takes an account back, so devices added by anyone else must go too.
            $user->passkeys()->delete();
            AccountSecurity::of($user->id)->update(['password_set' => true]);
            Access::notify($user->id, 'Your password was changed', null, essential: true);
        });
        abort_unless($status === Password::PASSWORD_RESET, 422, 'This reset link is invalid or expired.');

        return ['message' => 'Password updated. You can sign in now.'];
    }

    public function notices(Request $request)
    {
        return Notice::where('user_id', $request->user()->id)->latest()->limit(50)->get();
    }

    public function readNotices(Request $request)
    {
        // With an id, only that notice is marked; without one, all of them.
        $id = $request->validate(['id' => 'nullable|string'])['id'] ?? null;
        Notice::where('user_id', $request->user()->id)->whereNull('read_at')->when($id, fn ($q) => $q->whereKey($id))->update(['read_at' => now()]);

        return response()->noContent();
    }

    private function payload(User $user): array
    {
        $data = [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role,
            'verified' => $user->hasVerifiedEmail(),
            'photo_url' => $user->photoUrl(),
            'unread' => Notice::where('user_id', $user->id)->whereNull('read_at')->count(),
            'features' => [],
        ];
        $evaluator = app(FeatureEvaluator::class);
        $enabled = fn (TrainerProfile $t, ?bool $operational = null) => array_values(array_column(array_filter($evaluator->all($t, $operational), fn ($f) => $f['enabled']), 'feature_key'));

        if ($user->role === 'trainer') {
            $t = $user->trainer;
            $t->setRelation('user', $user);
            $commercialState = Access::commercialState($t);
            $commissionOverdue = Commissions::overdue($t);
            $operational = Access::operational($t, $commercialState, $commissionOverdue);
            $data['trainer'] = $t->only(['id', 'display_name', 'bio', 'specialties', 'experience', 'timezone', 'review_state', 'review_note', 'listed'])
                + ['commercial_state' => $commercialState, 'operational' => $operational, 'commission_overdue' => $commissionOverdue];
            $data['features'] = $enabled($t, $operational);
        }
        if ($user->role === 'client') {
            $rel = Relationship::with('trainer')->where('client_id', $user->client->id)->where('status', 'active')->first();
            $data['client'] = Arr::only($user->client->toArray(), ['id', 'timezone', 'weight_unit', 'preferences', 'limitations', 'date_of_birth', 'gender']);
            $data['connection'] = $rel ? ['id' => $rel->id, 'trainer_name' => $rel->trainer->display_name, 'trainer_photo' => $rel->trainer->user->photoUrl()] : null;
            $data['features'] = $rel ? $enabled($rel->trainer) : [];
        }

        return $data;
    }
}
