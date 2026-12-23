<?php

namespace App\Domain\Account;

use App\Models\PushSubscription;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class PushSender
{
    public function configured(): bool
    {
        return filled(config('providers.push.public_key')) && filled(config('providers.push.private_key'));
    }

    /** Only real browser push services are contacted, so a forged endpoint cannot make the server call other hosts. */
    public static function allowedEndpoint(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');

        return ($parts['scheme'] ?? '') === 'https'
            && preg_match('/(^|\.)(fcm\.googleapis\.com|push\.services\.mozilla\.com|notify\.windows\.com|push\.apple\.com)$/', $host) === 1;
    }

    /** True when delivered; false when the subscription is gone and was removed. Other failures throw. */
    public function send(PushSubscription $subscription, array $payload, int $ttl = 86400): bool
    {
        $push = new WebPush(['VAPID' => [
            'subject' => config('providers.push.subject'),
            'publicKey' => config('providers.push.public_key'),
            'privateKey' => config('providers.push.private_key'),
        ]]);
        $report = $push->sendOneNotification(
            Subscription::create(['endpoint' => $subscription->endpoint, 'keys' => ['p256dh' => $subscription->public_key, 'auth' => $subscription->auth_token]]),
            json_encode($payload),
            // Held while the device is off (a day, or only as long as a call rings); high urgency wakes a sleeping phone.
            ['TTL' => $ttl, 'urgency' => 'high'],
        );
        if ($report->isSuccess()) {
            return true;
        }
        if ($report->isSubscriptionExpired()) {
            $subscription->delete();

            return false;
        }
        throw new \RuntimeException('Push service rejected the message: '.($report->getResponse()?->getStatusCode() ?? 'no response'));
    }
}
