<?php

namespace App\Domain\Account;

use App\Models\AccountSecurity;
use Illuminate\Support\Str;

/** RFC 6238 time-based one-time passwords (SHA-1, 30 seconds, 6 digits). */
class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function secret(): string
    {
        return self::encode(random_bytes(20));
    }

    public static function uri(string $secret, string $account): string
    {
        $issuer = rawurlencode('Nexis Trainer');

        return "otpauth://totp/$issuer:".rawurlencode($account)."?secret=$secret&issuer=$issuer&digits=6&period=30";
    }

    public static function code(string $secret, ?int $step = null): string
    {
        $step ??= intdiv(now()->getTimestamp(), 30);
        $hash = hash_hmac('sha1', pack('J', $step), self::decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($value % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** The matching time step, or null. Steps at or before $after are refused so a code works once. */
    public static function match(string $secret, string $code, ?int $after = null): ?int
    {
        $now = intdiv(now()->getTimestamp(), 30);
        foreach ([$now - 1, $now, $now + 1] as $step) {
            if (($after === null || $step > $after) && hash_equals(self::code($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    public static function enabled(int $userId): bool
    {
        return AccountSecurity::where('user_id', $userId)->whereNotNull('totp_confirmed_at')->exists();
    }

    /** Accepts an authenticator code or an unused recovery code, and consumes it. */
    public static function consume(int $userId, string $input): bool
    {
        $security = AccountSecurity::where('user_id', $userId)->whereNotNull('totp_confirmed_at')->lockForUpdate()->first();
        if (! $security) {
            return false;
        }
        $input = trim($input);
        if (preg_match('/^\d{6}$/', $input)) {
            $step = self::match($security->totp_secret, $input, $security->totp_last_step);
            if ($step === null) {
                return false;
            }
            $security->update(['totp_last_step' => $step]);

            return true;
        }
        $hash = hash('sha256', Str::lower($input));
        $codes = $security->recovery_codes ?? [];
        if (! in_array($hash, $codes, true)) {
            return false;
        }
        $security->update(['recovery_codes' => array_values(array_diff($codes, [$hash]))]);

        return true;
    }

    private static function encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(fn ($chunk) => self::ALPHABET[bindec(str_pad($chunk, 5, '0'))], str_split($bits, 5)));
    }

    private static function decode(string $secret): string
    {
        $bits = '';
        foreach (str_split(strtoupper($secret)) as $char) {
            $index = strpos(self::ALPHABET, $char);
            if ($index !== false) {
                $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
            }
        }
        $bytes = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $bytes .= chr(bindec($chunk));
            }
        }

        return $bytes;
    }
}
