<?php

namespace App\Domain\Account;

use App\Models\PlatformSetting;

/** Platform-managed support contact and legal texts. The built-in texts are drafts for legal review, not legal advice. */
class Legal
{
    public const DOCUMENTS = ['terms' => 'Terms of use', 'privacy' => 'Privacy notice'];

    private const DRAFT_VERSION = 'draft-1';

    public static function setting(string $key): ?string
    {
        return PlatformSetting::where('key', $key)->value('value');
    }

    public static function put(string $key, ?string $value): void
    {
        PlatformSetting::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    public static function document(string $doc): array
    {
        abort_unless(isset(self::DOCUMENTS[$doc]), 404);
        $body = self::setting("{$doc}_body");

        return [
            'doc' => $doc,
            'title' => self::DOCUMENTS[$doc],
            'version' => $body ? self::setting("{$doc}_version") : self::DRAFT_VERSION,
            'body' => $body ?: self::draft($doc),
            'reviewed' => $body !== null && self::setting("{$doc}_reviewed") === '1',
            'updated_at' => PlatformSetting::where('key', "{$doc}_body")->first()?->updated_at,
        ];
    }

    private static function draft(string $doc): string
    {
        return $doc === 'terms' ? <<<'TXT'
        1. What Nexis provides
        Nexis Trainer is software that independent personal trainers use to coach their trainees. Each trainer is responsible for the coaching they provide. Nexis does not employ trainers.

        2. Not medical advice
        Workouts, nutrition logs and messages are not medical advice. Speak to a qualified health professional before starting or changing exercise or diet, and stop if you feel pain or unwell. In an emergency contact local emergency services.

        3. Accounts
        Keep your sign-in details private, give accurate information and tell us if you think your account has been accessed without permission.

        4. Payments
        Trainee fees are agreed with and paid to the trainer. Trainers pay Nexis for the platform separately. Refund rules are not yet defined in this draft.

        5. Acceptable use
        Do not upload unlawful, abusive or harmful content, or try to access other people's data. Accounts that do so may be suspended.

        6. Ending your account
        You can ask for your account to be closed from your account page. Some financial and audit records may have to be kept.

        [TO BE COMPLETED BY LEGAL REVIEW: operator's legal name and address, governing law, liability, refunds, age requirements.]
        TXT
        : <<<'TXT'
        1. What we collect
        Account details (name, email, phone), trainer profiles, coaching records (workouts, meals, measurements, check-ins, notes), messages and attachments, payment proofs, device sessions and security logs.

        2. Why we use it
        To run your account, connect you with your trainer, send notices you have chosen to receive and keep the service secure.

        3. Who can see it
        Your connected trainer sees the information you choose to share. Access ends for them when the connection ends. Platform administrators can access data needed for support, billing and safety.

        4. Service providers
        Email, SMS, sign-in, push, meeting and AI providers receive only what they need, and only when those features are switched on.

        5. Security
        Data is protected by access controls and encrypted connections in production. Messages are not end-to-end encrypted.

        6. Your choices
        You can download your data, change notification settings, withdraw sharing consent and request account closure.

        [TO BE COMPLETED BY LEGAL REVIEW: data controller details, legal bases, retention periods, international transfers, complaint contact.]
        TXT;
    }
}
