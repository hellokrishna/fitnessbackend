<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Entitlements\FeatureEvaluator;
use App\Models\ClientProfile;
use App\Models\Notice;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:190|unique:users',
            'phone' => ['nullable', 'regex:/^\+[1-9]\d{7,14}$/', 'unique:users'],
            'password' => ['required', 'confirmed', PasswordRule::min(10)],
            'role' => 'required|in:trainer,client', // public signup can never create a Super Admin
            'accept_terms' => 'accepted',
        ]);

        $user = DB::transaction(function () use ($data) {
            $user = new User(['name' => $data['name'], 'email' => Str::lower($data['email']), 'phone' => $data['phone'] ?? null, 'password' => $data['password']]);
            $user->role = $data['role'];
            $user->save();
            if ($user->role === 'trainer') {
                TrainerProfile::create(['user_id' => $user->id, 'display_name' => $user->name]);
            } else {
                ClientProfile::create(['user_id' => $user->id]);
            }

            return $user;
        });

        event(new Registered($user));
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json($this->payload($user->fresh()), 201);
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = User::where('email', Str::lower($data['email']))->first();
        if (! $user || ! Hash::check($data['password'], $user->password) || in_array($user->status, ['suspended', 'closed'])) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match an active account.']);
        }

        // Super Admin sign-in always needs a second factor.
        if ($user->role === 'super_admin') {
            $challenge = Str::random(40);
            $code = (string) random_int(100000, 999999);
            Cache::put("mfa:$challenge", ['user' => $user->id, 'hash' => Hash::make($code), 'tries' => 0], now()->addMinutes(10));
            Mail::raw("Your Nexis admin sign-in code is $code. It expires in 10 minutes.", fn ($m) => $m->to($user->email)->subject('Nexis sign-in code'));

            return response()->json(['mfa_required' => true, 'challenge' => $challenge]);
        }

        return $this->signIn($request, $user);
    }

    public function mfa(Request $request)
    {
        $data = $request->validate(['challenge' => 'required|string', 'code' => 'required|digits:6']);
        $key = "mfa:{$data['challenge']}";
        $entry = Cache::get($key);
        abort_unless($entry && $entry['tries'] < 5, 422, 'The code has expired. Sign in again.');
        if (! Hash::check($data['code'], $entry['hash'])) {
            $entry['tries']++;
            Cache::put($key, $entry, now()->addMinutes(10));
            abort(422, 'Incorrect code.');
        }
        Cache::forget($key);

        return $this->signIn($request, User::findOrFail($entry['user']));
    }

    private function signIn(Request $request, User $user)
    {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json($this->payload($user));
    }

    public function logout(Request $request)
    {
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
        $user = User::findOrFail($id);
        abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403);
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return redirect(config('nexis.frontend_url').'/login?verified=1');
    }

    public function resend(Request $request)
    {
        if (! $request->user()->hasVerifiedEmail()) {
            $request->user()->sendEmailVerificationNotification();
        }

        return response()->noContent();
    }

    public function forgot(Request $request)
    {
        $request->validate(['email' => 'required|email']);
        Password::sendResetLink(['email' => Str::lower($request->email)]);

        return ['message' => 'If that account exists, a reset link has been sent.'];
    }

    public function reset(Request $request)
    {
        $data = $request->validate(['token' => 'required', 'email' => 'required|email', 'password' => ['required', 'confirmed', PasswordRule::min(10)]]);
        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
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
        Notice::where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->noContent();
    }

    private function payload(User $user): array
    {
        $data = [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role,
            'verified' => $user->hasVerifiedEmail(),
            'unread' => Notice::where('user_id', $user->id)->whereNull('read_at')->count(),
            'features' => [],
        ];
        $evaluator = app(FeatureEvaluator::class);
        $enabled = fn (TrainerProfile $t) => array_values(array_column(array_filter($evaluator->all($t), fn ($f) => $f['enabled']), 'feature_key'));

        if ($user->role === 'trainer') {
            $t = $user->trainer;
            $data['trainer'] = $t->only(['id', 'display_name', 'bio', 'specialties', 'experience', 'timezone', 'review_state', 'review_note'])
                + ['commercial_state' => Access::commercialState($t), 'operational' => Access::operational($t)];
            $data['features'] = $enabled($t);
        }
        if ($user->role === 'client') {
            $rel = Relationship::with('trainer')->where('client_id', $user->client->id)->where('status', 'active')->first();
            $data['client'] = $user->client->only(['id', 'timezone', 'weight_unit', 'preferences', 'limitations']);
            $data['connection'] = $rel ? ['id' => $rel->id, 'trainer_name' => $rel->trainer->display_name] : null;
            $data['features'] = $rel ? $enabled($rel->trainer) : [];
        }

        return $data;
    }
}
