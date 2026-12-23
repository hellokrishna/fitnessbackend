<?php

namespace App\Domain\Account;

use App\Domain\Access;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * A payment is waiting on the Super Admin: in-app notice and push as usual, plus an email with the
 * receipt attached so it can be checked from the inbox. Approval still happens in the app.
 */
class ProofAlert
{
    public static function send(User $from, string $what, string $page, int $amountMinor, string $currency, ?string $reference, string $proofPath): void
    {
        $admins = User::where('role', 'super_admin')->where('status', 'active')->get(['id', 'email']);
        foreach ($admins as $admin) {
            // email: false, because the message below replaces the generic notice email.
            Access::notify($admin->id, "$what payment proof from {$from->name}", $page, email: false);
        }

        $body = implode("\n", [
            "$what payment waiting for your approval.",
            '',
            "From: {$from->name} ({$from->email}), {$from->role}",
            'Amount: '.$currency.' '.number_format($amountMinor / 100, 2),
            'Reference: '.($reference ?: 'none given'),
            '',
            'The receipt is attached. Review it here: '.config('nexis.frontend_url').$page,
        ]);
        $subject = "Nexis: approve $what payment from {$from->name}";
        $file = Storage::disk('local')->path($proofPath);
        $as = 'payment-receipt.'.pathinfo($proofPath, PATHINFO_EXTENSION);

        // After the response, so the person uploading does not wait for the mail server.
        defer(function () use ($admins, $body, $subject, $file, $as) {
            foreach ($admins as $admin) {
                rescue(fn () => Mail::raw($body, fn ($m) => $m->to($admin->email)->subject($subject)->attach($file, ['as' => $as])));
            }
        });
    }
}
