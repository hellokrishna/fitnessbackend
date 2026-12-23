<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Account\ProofAlert;
use App\Domain\Commissions;
use App\Domain\Refunds;
use App\Models\ClientInvoice;
use App\Models\CommissionStatement;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FinanceController extends Controller
{
    // ---- refunds, reversals and voids (trainer's own client money) ----

    public function refund(Request $request, string $id)
    {
        $t = Access::trainer($request->user());
        $payment = Payment::whereIn('invoice_id', $this->invoicesOf($t)->select('id'))->findOrFail($id);
        $data = $request->validate([
            'type' => 'required|in:refund,reversal', 'amount_minor' => 'required|integer|min:1',
            'reason' => 'required|string|max:255', 'refunded_on' => 'required|date|before_or_equal:tomorrow',
            'credits_to_remove' => 'nullable|integer|min:0', 'request_key' => 'required|string|max:64',
        ]);

        return Refunds::refund($payment, $data, $request->user());
    }

    public function void(Request $request, string $id)
    {
        $t = Access::trainer($request->user());
        $invoice = $this->invoicesOf($t)->findOrFail($id);
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return Refunds::void($invoice, $data['reason'], $request->user());
    }

    private function invoicesOf(TrainerProfile $t)
    {
        return ClientInvoice::whereIn('relationship_id', Relationship::where('trainer_id', $t->id)->select('id'));
    }

    public function trainerReversals(Request $request)
    {
        return PaymentReversal::where('trainer_id', Access::trainer($request->user())->id)->orderByDesc('id')->limit(500)->get();
    }

    public function clientReversals(Request $request)
    {
        $client = Access::client($request->user());
        $invoices = ClientInvoice::whereIn('relationship_id', Relationship::where('client_id', $client->id)->select('id'))->select('id');

        return PaymentReversal::whereIn('invoice_id', $invoices)->orderByDesc('id')->limit(500)->get();
    }

    // ---- commission statements: trainer side ----

    public function trainerCommissions(Request $request)
    {
        // Recovery route: stays available when the plan has lapsed.
        $t = Access::trainer($request->user(), false);

        return [
            'statements' => CommissionStatement::where('trainer_id', $t->id)->orderByDesc('id')->limit(100)->get()
                ->map(fn ($s) => Commissions::withAging($s)),
            'unbilled' => Commissions::unbilled($t->id)->values(),
            'outstanding' => Commissions::aging($t->id),
        ];
    }

    public function submitSettlement(Request $request, string $id)
    {
        $t = Access::trainer($request->user(), false);
        CommissionStatement::where('trainer_id', $t->id)->findOrFail($id);
        $data = $request->validate(['reference' => 'nullable|string|max:100', 'proof' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:5120']);

        $statement = DB::transaction(function () use ($request, $id, $data) {
            $statement = CommissionStatement::lockForUpdate()->findOrFail($id);
            abort_unless($statement->status === 'issued', 409, 'This statement is not awaiting payment.');
            $statement->update([
                'status' => 'submitted', 'reference' => $data['reference'] ?? null, 'submitted_at' => now(), 'review_note' => null,
                'proof_path' => $request->file('proof')->store('proofs/commission', 'local'),
            ]);

            return $statement;
        });
        Access::audit($request->user(), 'commission.proof_submitted', $statement);
        ProofAlert::send($request->user(), "Commission {$statement->number}", '/admin/commissions', $statement->amount_minor, $statement->currency, $statement->reference, $statement->proof_path);

        return $statement;
    }

    // ---- commission statements: admin side ----

    public function adminCommissions(Request $request)
    {
        $data = $request->validate(['status' => 'nullable|in:issued,submitted,settled', 'trainer_id' => 'nullable|string']);
        $names = TrainerProfile::pluck('display_name', 'id');

        return [
            'today' => Commissions::today(),
            'timezone' => config('finance.commission_timezone'),
            'statements' => CommissionStatement::with('trainer:id,display_name')
                ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
                ->when($data['trainer_id'] ?? null, fn ($q, $id) => $q->where('trainer_id', $id))
                ->orderByRaw("status = 'submitted' desc")->orderByDesc('id')->paginate(30)
                ->through(fn ($s) => Commissions::withAging($s)),
            'unbilled' => Commissions::unbilled()->map(fn ($r) => $r + ['trainer' => $names[$r['trainer_id']] ?? ''])->values(),
            'outstanding' => Commissions::aging(),
        ];
    }

    public function generate(Request $request)
    {
        $data = $request->validate([
            'period_end' => 'required|date_format:Y-m-d|before_or_equal:'.Commissions::today(),
            'trainer_id' => 'nullable|string|exists:trainer_profiles,id',
        ]);
        $result = Commissions::generate($data['period_end'], $data['trainer_id'] ?? null, $request->user());

        return ['created' => count($result['created']), 'carried' => $result['carried']];
    }

    public function settlementProof(string $id)
    {
        $statement = CommissionStatement::whereNotNull('proof_path')->findOrFail($id);

        return Storage::disk('local')->response($statement->proof_path);
    }

    public function reviewSettlement(Request $request, string $id)
    {
        $data = $request->validate(['decision' => 'required|in:confirm,reject', 'note' => 'required_if:decision,reject|nullable|string|max:255']);

        return Commissions::review(CommissionStatement::findOrFail($id), $data['decision'], $data['note'] ?? null, $request->user());
    }
}
