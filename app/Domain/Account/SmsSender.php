<?php

namespace App\Domain\Account;

use Illuminate\Support\Facades\Http;

/**
 * Generic HTTP SMS gateway: POST providers.sms.url with a bearer token and JSON {to, from, message}.
 * Any non-2xx answer is a failure.
 */
class SmsSender
{
    public function configured(): bool
    {
        return filled(config('providers.sms.url'));
    }

    public function send(string $to, string $message): void
    {
        abort_unless($this->configured(), 503, 'SMS is not available.');
        $request = Http::timeout(10)->acceptJson();
        if ($token = config('providers.sms.token')) {
            $request = $request->withToken($token);
        }
        $request->post(config('providers.sms.url'), ['to' => $to, 'from' => config('providers.sms.sender'), 'message' => $message])->throw();
    }
}
