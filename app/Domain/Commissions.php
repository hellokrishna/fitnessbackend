<?php

namespace App\Domain;

use App\Models\CommissionEntry;
use App\Models\CommissionStatement;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Commission is a receivable from the trainer to Nexis, billed by statement and settled manually. */
class Commissions
{
    public static function today(): string
    {
        return now(config('finance.commission_timezone'))->toDateString();
    }

    /**
     * Bills every not-yet-billed entry dated up to the end of $periodEnd, one statement per trainer and currency.
     * Running it again creates nothing new. A net credit is carried forward instead of being billed.
     *
     * @return array{created:list<CommissionStatement>,carried:int}
     */
    public static function generate(string $periodEnd, ?string $trainerId, ?User $admin): array
    {
        $admin ??= User::where('role', 'super_admin')->where('status', 'active')->orderBy('id')->first();
        if (! $admin) {
            return ['created' => [], 'carried' => 0];
        }
        $tz = config('finance.commission_timezone');
        $cutoff = Carbon::parse($periodEnd, $tz)->endOfDay()->utc();
        $trainers = CommissionEntry::whereNull('statement_id')->where('status', 'accrued')->where('created_at', '<=', $cutoff)
            ->when($trainerId, fn ($q) => $q->where('trainer_id', $trainerId))->distinct()->pluck('trainer_id');

        $created = [];
        $carried = 0;
        foreach ($trainers as $id) {
            DB::transaction(function () use ($id, $cutoff, $tz, $periodEnd, $admin, &$created, &$carried) {
                $trainer = TrainerProfile::lockForUpdate()->findOrFail($id);
                $groups = CommissionEntry::where('trainer_id', $id)->whereNull('statement_id')->where('status', 'accrued')
                    ->where('created_at', '<=', $cutoff)->lockForUpdate()->get()->groupBy('currency');
                foreach ($groups as $currency => $entries) {
                    $total = (int) $entries->sum('amount_minor');
                    if ($total <= 0) {
                        $carried++;

                        continue;
                    }
                    $statement = CommissionStatement::create([
                        'trainer_id' => $id, 'number' => Access::number('CST'), 'currency' => $currency,
                        'period_start' => $entries->min('created_at')->copy()->setTimezone($tz)->toDateString(),
                        'period_end' => $periodEnd, 'amount_minor' => $total, 'generated_by' => $admin->id,
                        // Trainers settle last month's commission before this month ends.
                        'due_on' => Carbon::parse(self::today(), $tz)->endOfMonth()->toDateString(),
                    ]);
                    CommissionEntry::whereKey($entries->modelKeys())->update(['statement_id' => $statement->id]);
                    Access::audit($admin, 'commission.statement_issued', $statement, ['amount_minor' => $total]);
                    Access::notify($trainer->user_id, "Commission statement {$statement->number} is ready", '/trainer/billing');
                    $created[] = $statement;
                }
            });
        }

        return ['created' => $created, 'carried' => $carried];
    }

    public static function review(CommissionStatement $statement, string $decision, ?string $note, User $admin): CommissionStatement
    {
        return DB::transaction(function () use ($statement, $decision, $note, $admin) {
            $statement = CommissionStatement::lockForUpdate()->findOrFail($statement->id);
            if ($decision === 'confirm' && $statement->status === 'settled') {
                return $statement;
            }
            abort_unless($statement->status === 'submitted', 409, 'No settlement proof is awaiting review.');
            if ($decision === 'confirm') {
                $statement->update(['status' => 'settled', 'settled_at' => now(), 'settled_by' => $admin->id, 'review_note' => null]);
                CommissionEntry::where('statement_id', $statement->id)->update(['status' => 'settled']);
                Access::audit($admin, 'commission.settled', $statement, ['amount_minor' => $statement->amount_minor]);
                Access::notify($statement->trainer->user_id, "Commission statement {$statement->number} is settled", '/trainer/billing', essential: true);
            } else {
                $statement->update(['status' => 'issued', 'review_note' => $note]);
                Access::audit($admin, 'commission.proof_rejected', $statement, ['note' => $note]);
                Access::notify($statement->trainer->user_id, "Settlement proof for {$statement->number} needs correction", '/trainer/billing', essential: true);
            }

            return $statement;
        });
    }

    /** Aged by days past the due date. */
    public static function withAging(CommissionStatement $s): array
    {
        $overdue = $s->status === 'settled' ? 0 : max(0, (int) Carbon::parse($s->due_on->toDateString())->diffInDays(Carbon::parse(self::today()), false));

        return $s->toArray() + [
            'days_overdue' => $overdue,
            'bucket' => $s->status === 'settled' ? null : ($overdue === 0 ? 'Not yet due' : ($overdue <= 30 ? '1-30 days' : ($overdue <= 60 ? '31-60 days' : '61+ days'))),
        ];
    }

    /** Outstanding (issued or awaiting confirmation) totals per currency and age bucket. */
    public static function aging(?string $trainerId = null): array
    {
        $rows = [];
        foreach (CommissionStatement::whereIn('status', ['issued', 'submitted'])->when($trainerId, fn ($q) => $q->where('trainer_id', $trainerId))->get() as $s) {
            $bucket = self::withAging($s)['bucket'];
            $rows[$s->currency] ??= ['currency' => $s->currency, 'total_minor' => 0, 'buckets' => ['Not yet due' => 0, '1-30 days' => 0, '31-60 days' => 0, '61+ days' => 0]];
            $rows[$s->currency]['total_minor'] += $s->amount_minor;
            $rows[$s->currency]['buckets'][$bucket] += $s->amount_minor;
        }

        return array_values($rows);
    }

    /** An issued statement past its due date, with no settlement proof waiting for review. */
    public static function overdue(TrainerProfile $trainer): bool
    {
        return CommissionStatement::where('trainer_id', $trainer->id)->where('status', 'issued')
            ->whereDate('due_on', '<', self::today())->exists();
    }

    /** Bill every trainer for commission earned up to the last day of the previous month. */
    public static function billPreviousMonth(): int
    {
        $end = Carbon::parse(self::today(), config('finance.commission_timezone'))->subMonthNoOverflow()->endOfMonth()->toDateString();

        return count(self::generate($end, null, null)['created']);
    }

    /** Commission accrued (net of reversals) that is not on any statement yet. */
    public static function unbilled(?string $trainerId = null)
    {
        return CommissionEntry::whereNull('statement_id')->where('status', 'accrued')
            ->when($trainerId, fn ($q) => $q->where('trainer_id', $trainerId))
            ->selectRaw('trainer_id, currency, sum(amount_minor) as total, count(*) as entries')->groupBy('trainer_id', 'currency')->get()
            ->map(fn ($r) => ['trainer_id' => $r->trainer_id, 'currency' => $r->currency, 'amount_minor' => (int) $r->total, 'entries' => (int) $r->entries]);
    }
}
