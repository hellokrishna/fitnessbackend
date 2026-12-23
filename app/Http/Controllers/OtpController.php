<?php

namespace App\Http\Controllers;

use App\Domain\Account\SmsSender;
use App\Models\AccountSecurity;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** Sign-in by text message, only for numbers the account holder has verified. */
class OtpController extends Controller
{
    private const MESSAGE = 'If that number is verified on an account, a sign-in code has been sent.';

    /** Accepts spaces and local Nepali mobile numbers (default +977). */
    private function phone(Request $request): string
    {
        $phone = preg_replace('/[\s\-()]/', '', (string) $request->input('phone'));
        if (preg_match('/^9\d{9}$/', $phone)) {
            $phone = '+977'.$phone;
        }
        abort_unless(preg_match('/^\+[1-9]\d{7,14}$/', $phone), 422, 'Enter a phone number with its country code.');

        return $phone;
    }

    private function account(string $phone): ?User
    {
        $user = User::where('phone', $phone)->first();

        return $user && ! in_array($user->status, ['suspended', 'closed'])
            && AccountSecurity::where('user_id', $user->id)->where('verified_phone', $phone)->exists() ? $user : null;
    }

    public function request(Request $request, SmsSender $sms)
    {
        abort_unless($sms->configured(), 503, 'Phone sign-in is not available.');
        $phone = $this->phone($request);
        $hash = sha1($phone);
        abort_if(RateLimiter::tooManyAttempts("otp-min:$hash", 1), 429, 'Wait a minute before requesting another code.');
        abort_if(RateLimiter::tooManyAttempts("otp-hour:$hash", 5), 429, 'Too many codes requested for this number. Try again later.');
        // Limits apply whether or not the number is known, so they reveal nothing.
        RateLimiter::hit("otp-min:$hash", 60);
        RateLimiter::hit("otp-hour:$hash", 3600);

        if ($this->account($phone)) {
            $code = (string) random_int(100000, 999999);
            Cache::put("otp:$hash", ['hash' => Hash::make($code), 'tries' => 0], now()->addMinutes(5));
            try {
                $sms->send($phone, "Your Nexis sign-in code is $code. It expires in 5 minutes. Do not share it.");
            } catch (\Throwable $e) {
                report($e);
                abort(503, 'The text message could not be sent. Try again later or use your email.');
            }
        }

        return ['message' => self::MESSAGE];
    }

    public function verify(Request $request, AuthController $auth)
    {
        $data = $request->validate(['code' => 'required|digits:6']);
        $phone = $this->phone($request);
        $key = 'otp:'.sha1($phone);
        $entry = Cache::get($key);
        abort_unless($entry && $entry['tries'] < 5, 422, 'The code is incorrect or has expired.');
        if (! Hash::check($data['code'], $entry['hash'])) {
            $entry['tries']++;
            Cache::put($key, $entry, now()->addMinutes(5));
            abort(422, 'The code is incorrect or has expired.');
        }
        Cache::forget($key);
        $user = $this->account($phone);
        abort_unless($user, 422, 'The code is incorrect or has expired.');

        return response()->json($auth->completeLogin($request, $user));
    }
}
