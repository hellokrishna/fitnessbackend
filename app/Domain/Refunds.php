<?php

namespace App\Domain;

use App\Models\ClientInvoice;
use App\Models\ClientPackage;
use App\Models\CommissionEntry;
use App\Models\CreditLedger;
use App\Models\Payment;
use App\Models\PaymentProof;
use App\Models\PaymentReversal;
use App\Models\Relationship;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Refunds, reversals and voids are compensating records. Receipts and ledger rows are never changed. */
class Refunds
{
    /**
     * @param  array{amount_minor:int,type:string,reason:string,refunded_on:string,request_key:string,credits_to_remove?:int|null}  $data
     */
    public static function refund(Payment $payment, array $data, User $actor): PaymentReversal
    {
        return DB::transaction(function () use ($payment, $data, $actor) {
            // The invoice lock serialises refunds with payment verification.
            $invoice = ClientInvoice::lockForUpdate()->findOrFail($payment->invoice_id);
            $existing = PaymentReversal::where('payment_id', $payment->id)->where('request_key', $data['request_key'])->first();
            if ($existing) {
                return $existing;
            }
            $amount = (int) $data['amount_minor'];
            $before = (int) PaymentReversal::where('payment_id', $payment->id)->sum('amount_minor');
            abort_if($amount > $payment->amount_minor - $before, 422, 'Amount exceeds what is left of this receipt.');

            $package = ClientPackage::where('invoice_id', $invoice->id)->lockForUpdate()->first();
            $paidAfter = $invoice->paid_minor - $amount;
            [$removed, $expire] = self::creditAdjustment($package, $invoice, $amount, $paidAfter, $data['credits_to_remove'] ?? null);

            $reversal = PaymentReversal::create([
                'payment_id' => $payment->id, 'invoice_id' => $invoice->id, 'trainer_id' => $invoice->relationship->trainer_id,
                'number' => Access::number('CRN'), 'type' => $data['type'], 'amount_minor' => $amount, 'currency' => $invoice->currency,
                'reason' => $data['reason'], 'refunded_on' => $data['refunded_on'], 'credits_removed' => $removed,
                'request_key' => $data['request_key'], 'actor_id' => $actor->id,
            ]);

            if ($removed > 0) {
                CreditLedger::create(['client_package_id' => $package->id, 'event' => 'adjust', 'delta' => -$removed, 'source_key' => "refund:{$reversal->id}"]);
            }
            if ($expire && $package->expires_at->isFuture()) {
                $package->update(['expires_at' => now()]);
            }

            // A granted invoice closes once money goes back; an unfinished one stays payable.
            $invoice->paid_minor = $paidAfter;
            $invoice->status = $package
                ? ($paidAfter === 0 ? 'refunded' : 'part_refunded')
                : ($paidAfter === 0 ? 'issued' : 'partially_paid');
            $invoice->save();
            if ($paidAfter === 0 && $package) {
                Points::packageRefunded($invoice);
            }

            self::reverseCommission($payment, $reversal, $before + $amount);

            Access::audit($actor, "payment.{$data['type']}", $reversal, ['amount_minor' => $amount, 'credits_removed' => $removed, 'reason' => $data['reason']]);
            Access::notify($invoice->relationship->client->user_id,
                ($data['type'] === 'refund' ? 'Refund' : 'Payment reversal')." recorded: {$reversal->number}", '/client/packages');

            return $reversal;
        });
    }

    /** @return array{0:int,1:bool} credits to remove (never below a zero balance) and whether access ends now */
    private static function creditAdjustment(?ClientPackage $package, ClientInvoice $invoice, int $amount, int $paidAfter, ?int $requested): array
    {
        if (! $package) {
            abort_if($requested > 0, 422, 'No session credits were granted for this invoice.');

            return [0, false];
        }
        $balance = max(0, (int) $package->ledger()->sum('delta'));
        if ($paidAfter === 0) {
            return [$balance, true]; // everything returned: nothing is left to use
        }
        if ($requested !== null) {
            abort_if($requested > $balance, 422, "Only $balance unused credits remain on this package.");

            return [$requested, false];
        }
        $granted = (int) $package->ledger()->where('event', 'grant')->sum('delta');
        // Proportional to all money returned so far, rounded up, less what earlier refunds already removed.
        // Rounding each refund on its own would take more credits the smaller the refunds were.
        $earlier = PaymentReversal::where('invoice_id', $invoice->id);
        $returned = (int) (clone $earlier)->sum('amount_minor') + $amount;
        $target = intdiv($granted * $returned + $invoice->amount_minor - 1, max(1, $invoice->amount_minor));
        $proportional = max(0, $target - (int) $earlier->sum('credits_removed'));

        return [min($balance, $proportional), false];
    }

    /** Cumulative rounding, so a full refund cancels exactly the commission that was accrued. */
    private static function reverseCommission(Payment $payment, PaymentReversal $reversal, int $totalReversed): void
    {
        $accrual = CommissionEntry::where('payment_id', $payment->id)->whereNull('reversal_id')->first();
        if (! $accrual) {
            return;
        }
        $already = -(int) CommissionEntry::where('payment_id', $payment->id)->whereNotNull('reversal_id')->sum('amount_minor');
        $target = intdiv($accrual->amount_minor * $totalReversed + intdiv($payment->amount_minor, 2), $payment->amount_minor);
        CommissionEntry::create([
            'trainer_id' => $accrual->trainer_id, 'payment_id' => $payment->id, 'reversal_id' => $reversal->id,
            'base_minor' => -$reversal->amount_minor, 'rate_bps' => $accrual->rate_bps,
            'amount_minor' => -($target - $already), 'currency' => $accrual->currency,
        ]);
    }

    /** When a connection ends, invoices with no money or proof on them are closed so nothing stays held. */
    public static function voidUnpaid(Relationship $rel, string $reason, User $actor): void
    {
        ClientInvoice::where('relationship_id', $rel->id)->where('status', 'issued')->where('paid_minor', 0)
            ->whereNotIn('id', PaymentProof::where('status', 'submitted')->select('invoice_id'))
            ->lockForUpdate()->get()->each(fn ($invoice) => self::void($invoice, $reason, $actor));
    }

    public static function void(ClientInvoice $invoice, string $reason, User $actor): ClientInvoice
    {
        return DB::transaction(function () use ($invoice, $reason, $actor) {
            $invoice = ClientInvoice::lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status === 'void') {
                return $invoice;
            }
            abort_if($invoice->paid_minor > 0, 409, 'Money has been received on this invoice. Record a refund or reversal instead.');
            abort_unless(in_array($invoice->status, ['issued', 'partially_paid']), 409, 'This invoice can no longer be voided.');
            $invoice->update(['status' => 'void', 'void_reason' => $reason, 'voided_at' => now()]);
            Points::release($invoice->relationship_id, $invoice->id);
            PaymentProof::where('invoice_id', $invoice->id)->where('status', 'submitted')
                ->update(['status' => 'rejected', 'review_note' => 'Invoice voided: '.mb_substr($reason, 0, 200)]);
            Access::audit($actor, 'invoice.voided', $invoice, ['reason' => $reason]);
            if ($actor->id !== $invoice->relationship->client->user_id) {
                Access::notify($invoice->relationship->client->user_id, "Invoice {$invoice->number} was voided", '/client/packages');
            }

            return $invoice;
        });
    }
}
