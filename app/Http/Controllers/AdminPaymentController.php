<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Points;
use App\Models\CommissionStatement;
use App\Models\PaymentProof;
use App\Models\PlatformInvoice;
use App\Models\SmartAiSubscription;
use App\Models\TrainerSubscription;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Every payment proof in one list: what trainers and trainees pay Nexis, and what trainees pay their trainer
 * for a package. The last kind is read only here, because the trainer is the one who receives that money.
 */
class AdminPaymentController extends Controller
{
    private const LIMIT = 200; // reviewed history per kind; waiting payments are never cut off

    public function index()
    {
        $smart = $this->rows(
            SmartAiSubscription::with('client.user:id,name'), 'status = ?', 'submitted',
            fn ($s) => $this->row('smart_ai', $s, $s->client->user->name, 'Smart AI, 30 days',
                match ($s->status) { 'submitted' => 'submitted', 'rejected' => 'rejected', default => 'approved' },
                $s->created_at, "smart-ai/{$s->id}/proof", '/admin/smart-ai', "smart-ai/{$s->id}/review", [
                    ['label' => 'Fee type', 'text' => 'One-time payment for 30 days. It does not renew by itself.'],
                    ['label' => 'Date paid', 'text' => $s->paid_on?->format('j M Y')],
                ], $s->review_note),
        );

        // An invoice nobody has paid yet is not a payment. A rejected one goes back to "issued" with a note.
        $invoices = PlatformInvoice::with('trainer:id,display_name')->where(fn ($q) => $q->whereIn('status', ['submitted', 'paid'])
            ->orWhere(fn ($q) => $q->where('status', 'issued')->whereNotNull('proof_path')));
        $terms = TrainerSubscription::whereIn('id', (clone $invoices)->select('subscription_id'))->pluck('terms', 'id');
        $plans = $this->rows(
            $invoices, 'status = ?', 'submitted',
            fn ($i) => $this->row('plan', $i, $i->trainer->display_name, "Plan invoice {$i->number}",
                match ($i->status) { 'submitted' => 'submitted', 'paid' => 'approved', default => 'rejected' },
                $i->paid_at ?? $i->updated_at, "invoices/{$i->id}/proof", '/admin/invoices', "invoices/{$i->id}/review",
                $this->planFees($i, $terms[$i->subscription_id] ?? []), $i->review_note),
        );

        $commissions = $this->rows(
            CommissionStatement::with('trainer:id,display_name')->where(fn ($q) => $q->whereIn('status', ['submitted', 'settled'])->orWhereNotNull('proof_path')),
            'status = ?', 'submitted',
            fn ($c) => $this->row('commission', $c, $c->trainer->display_name, "Commission statement {$c->number}",
                match ($c->status) { 'submitted' => 'submitted', 'settled' => 'approved', default => 'rejected' },
                $c->submitted_at ?? $c->updated_at, "finance/commissions/{$c->id}/proof", '/admin/commissions', "finance/commissions/{$c->id}/review", [
                    ['label' => 'Fee type', 'text' => 'Commission on payments the trainer verified'],
                    ['label' => 'Period', 'text' => $c->period_start?->format('j M Y').' to '.$c->period_end?->format('j M Y')],
                    ['label' => 'Due', 'text' => $c->due_on?->format('j M Y')],
                ], $c->review_note),
        );

        $packages = $this->rows(
            PaymentProof::with(['invoice.relationship.trainer:id,display_name', 'invoice.relationship.client.user:id,name']),
            'status = ?', 'submitted',
            fn ($p) => $this->packageRow($p),
        );

        // Payments Nexis has to check come first, then newest first.
        return $smart->concat($plans)->concat($commissions)->concat($packages)
            ->sortBy([fn ($a, $b) => [$this->waiting($b), $b['date']] <=> [$this->waiting($a), $a['date']]])
            ->values();
    }

    /** The receipt a trainee sent their trainer. Looking at it is recorded. */
    public function clientProof(Request $request, string $id)
    {
        $proof = PaymentProof::findOrFail($id);
        Access::audit($request->user(), 'payment.proof_viewed', $proof);

        return Storage::disk('local')->response($proof->proof_path);
    }

    private function waiting(array $row): bool
    {
        return $row['status'] === 'submitted' && $row['review_url'] !== null;
    }

    private function rows($query, string $waiting, string $value, \Closure $map): Collection
    {
        $pending = (clone $query)->whereRaw($waiting, [$value])->get();
        $history = (clone $query)->whereRaw("not ($waiting)", [$value])->latest('updated_at')->limit(self::LIMIT)->get();

        return $pending->concat($history)->map($map)->toBase();
    }

    /** The first invoice carries the one-time onboarding fee on top of the period fee; renewals do not. */
    private function planFees(PlatformInvoice $invoice, array $terms): array
    {
        $off = $invoice->points_used ? Points::worth($invoice->points_used) : 0;
        $period = $terms['price_minor'] ?? null;
        $lines = [['label' => 'Plan', 'text' => $terms['name'] ?? null]];
        if ($period !== null) {
            $every = ($terms['billing_interval'] ?? 'monthly') === 'yearly' ? 'year' : 'month';
            $onboarding = $invoice->renews_subscription_id ? 0 : max(0, $invoice->amount_minor + $off - $period);
            $lines[] = ['label' => "Period fee (every $every)", 'minor' => (int) $period];
            $lines[] = ['label' => 'Onboarding fee (one time)', 'minor' => (int) $onboarding];
        }
        if ($off) {
            $lines[] = ['label' => 'Reward points taken off', 'minor' => -$off];
        }

        return $lines;
    }

    private function packageRow(PaymentProof $proof): array
    {
        $invoice = $proof->invoice;
        $terms = $invoice->terms;
        $trainer = $invoice->relationship->trainer->display_name;
        $lines = [
            ['label' => 'Fee type', 'text' => 'One-time package payment. It does not renew by itself.'],
            ['label' => 'Package total', 'minor' => (int) $invoice->amount_minor],
            ['label' => 'Verified so far', 'minor' => (int) $invoice->paid_minor],
            ['label' => 'Includes', 'text' => ($terms['session_count'] ?? 0).' sessions, valid '.($terms['validity_days'] ?? 0).' days'],
            ['label' => 'Date paid', 'text' => $proof->paid_on?->format('j M Y')],
        ];
        if (! empty($terms['discount_minor'])) {
            $lines[] = ['label' => 'Discount', 'minor' => -$terms['discount_minor']];
        }
        if (! empty($terms['points_off_minor'])) {
            $lines[] = ['label' => 'Reward points taken off', 'minor' => -$terms['points_off_minor']];
        }

        return [
            'id' => $proof->id, 'type' => 'package', 'payer' => $invoice->relationship->client->user->name,
            'detail' => "{$terms['name']}, paid to {$trainer}",
            'status' => match ($proof->status) { 'verified' => 'approved', default => $proof->status },
            'amount_minor' => (int) $proof->amount_minor, 'currency' => $invoice->currency, 'reference' => $proof->reference,
            'date' => $proof->created_at?->toIso8601String(), 'lines' => $lines, 'note' => $proof->review_note,
            'proof_url' => "/api/v1/admin/client-proofs/{$proof->id}/file", 'page' => null, 'review_url' => null,
        ];
    }

    private function row(string $type, $payment, string $payer, string $detail, string $status, $date, string $proof, string $page, string $review, array $lines, ?string $note): array
    {
        return [
            'id' => $payment->id, 'type' => $type, 'payer' => $payer, 'detail' => $detail, 'status' => $status,
            'amount_minor' => (int) $payment->amount_minor, 'currency' => $payment->currency, 'reference' => $payment->reference,
            'date' => $date?->toIso8601String(), 'lines' => $lines, 'note' => $note,
            'proof_url' => $payment->proof_path ? "/api/v1/admin/$proof" : null,
            'page' => $page, 'review_url' => "admin/$review",
        ];
    }
}
