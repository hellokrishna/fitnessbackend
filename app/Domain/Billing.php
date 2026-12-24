<?php

namespace App\Domain;

use App\Models\Appointment;
use App\Models\ClientInvoice;
use App\Models\ClientPackage;
use App\Models\CommissionEntry;
use App\Models\CreditLedger;
use App\Models\Payment;
use App\Models\PaymentProof;
use App\Models\PlatformInvoice;
use App\Models\TrainerSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class Billing
{
    /** Trainer confirms money actually received. Safe to call twice: one payment per proof. */
    public static function verifyClientPayment(PaymentProof $proof, int $amountMinor, User $verifier): Payment
    {
        return DB::transaction(function () use ($proof, $amountMinor, $verifier) {
            $invoice = ClientInvoice::lockForUpdate()->findOrFail($proof->invoice_id);
            $proof = PaymentProof::lockForUpdate()->findOrFail($proof->id);
            if ($existing = Payment::where('proof_id', $proof->id)->first()) {
                return $existing;
            }
            abort_unless($proof->status === 'submitted', 409, 'This proof has already been reviewed.');
            abort_if(in_array($invoice->status, ['void', 'refunded', 'part_refunded']), 409, 'This invoice is closed. Ask the trainee to choose the package again.');
            abort_if($amountMinor > $invoice->amount_minor - $invoice->paid_minor, 422, 'Amount exceeds the outstanding balance.');

            $payment = Payment::create([
                'invoice_id' => $invoice->id, 'proof_id' => $proof->id, 'receipt_number' => Access::number('RCP'),
                'amount_minor' => $amountMinor, 'verified_by' => $verifier->id,
            ]);
            $proof->update(['status' => 'verified']);
            $invoice->paid_minor += $amountMinor;
            $invoice->status = $invoice->paid_minor >= $invoice->amount_minor ? 'paid' : 'partially_paid';
            $invoice->save();

            $trainerId = $invoice->relationship->trainer_id;
            $rate = (int) (TrainerSubscription::where('trainer_id', $trainerId)->whereIn('state', ['active', 'trial'])->latest()->first()?->terms['commission_bps'] ?? 0);
            if ($rate > 0) {
                CommissionEntry::create([
                    'trainer_id' => $trainerId, 'payment_id' => $payment->id, 'base_minor' => $amountMinor,
                    'rate_bps' => $rate, 'amount_minor' => intdiv($amountMinor * $rate + 5000, 10000), 'currency' => $invoice->currency,
                ]);
            }

            // Package access is granted only on full payment.
            if ($invoice->status === 'paid') {
                $package = ClientPackage::create([
                    'relationship_id' => $invoice->relationship_id, 'invoice_id' => $invoice->id, 'name' => $invoice->terms['name'],
                    'ai_food' => $invoice->terms['ai_food'] ?? false,
                    'starts_at' => now(), 'expires_at' => now()->addDays($invoice->terms['validity_days']),
                ]);
                if ($invoice->terms['session_count'] > 0) {
                    CreditLedger::create([
                        'client_package_id' => $package->id, 'event' => 'grant',
                        'delta' => $invoice->terms['session_count'], 'source_key' => "grant:{$invoice->id}",
                    ]);
                }
                Points::packagePaid($invoice);
                DB::afterCommit(function () use ($invoice, $verifier) {
                    try {
                        OnlinePlan::deliver($invoice, $verifier);
                    } catch (\Throwable $e) {
                        report($e); // the verified payment stands; the trainer can assign the plan by hand
                    }
                });
            }
            Access::audit($verifier, 'payment.verified', $payment, ['amount_minor' => $amountMinor]);

            return $payment;
        });
    }

    /** Consume one session credit for an appointment, exactly once. Returns false if no credit exists. */
    public static function consumeCredit(Appointment $appointment): bool
    {
        return DB::transaction(function () use ($appointment) {
            $key = "appointment:{$appointment->id}";
            if (CreditLedger::where('source_key', $key)->exists()) {
                return true;
            }
            $packages = ClientPackage::where('relationship_id', $appointment->relationship_id)
                ->where('expires_at', '>', now())->orderBy('expires_at')->lockForUpdate()->get();
            foreach ($packages as $package) {
                if ($package->ledger()->sum('delta') > 0) {
                    CreditLedger::create(['client_package_id' => $package->id, 'event' => 'consume', 'delta' => -1, 'source_key' => $key]);

                    return true;
                }
            }

            return false;
        });
    }

    /** Admin confirms a manual Nexis payment and activates exactly that subscription. */
    public static function settlePlatformInvoice(PlatformInvoice $invoice, User $admin): void
    {
        DB::transaction(function () use ($invoice, $admin) {
            $invoice = PlatformInvoice::lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status === 'paid') {
                return;
            }
            abort_unless($invoice->status === 'submitted', 409, 'No payment proof is awaiting review.');
            $invoice->update(['status' => 'paid', 'paid_at' => now()]);

            $sub = TrainerSubscription::findOrFail($invoice->subscription_id);
            // Renewal starts when the current paid period ends.
            $currentEnd = TrainerSubscription::where('trainer_id', $sub->trainer_id)->whereIn('state', ['active', 'trial'])->max('ends_at');
            $start = $currentEnd && now()->lt($currentEnd) ? \Illuminate\Support\Carbon::parse($currentEnd) : now();
            $sub->update([
                'state' => 'active', 'starts_at' => $start,
                'ends_at' => $sub->terms['billing_interval'] === 'yearly' ? $start->copy()->addYearNoOverflow() : $start->copy()->addMonthNoOverflow(),
            ]);
            $invoice->trainer->update(['commercial_state' => 'active']);
            // Confirming the payment also confirms the trainer. A rejection or suspension is only lifted on the trainer's own screen.
            $before = $invoice->trainer->review_state;
            if (in_array($before, ['draft', 'submitted', 'under_review'])) {
                $invoice->trainer->update(['review_state' => 'approved', 'review_note' => null, 'listed' => true]);
                Access::audit($admin, 'trainer.review', $invoice->trainer, ['before' => $before, 'after' => 'approved', 'reason' => "Payment confirmed for {$invoice->number}"]);
            }
            Points::trainerPaid($invoice->trainer);
            Access::audit($admin, 'platform_invoice.settled', $invoice);
            Access::notify($invoice->trainer->user_id, 'Your Nexis payment was confirmed', '/trainer/billing', essential: true);
        });
    }
}
