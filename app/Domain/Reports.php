<?php

namespace App\Domain;

use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\Checkin;
use App\Models\ClientInvoice;
use App\Models\ClientPackage;
use App\Models\ClientProfile;
use App\Models\CommissionEntry;
use App\Models\CommissionStatement;
use App\Models\Feature;
use App\Models\Goal;
use App\Models\Meal;
use App\Models\Measurement;
use App\Models\Notice;
use App\Models\Payment;
use App\Models\PaymentProof;
use App\Models\PaymentReversal;
use App\Models\PlanFeature;
use App\Models\PlatformInvoice;
use App\Models\Relationship;
use App\Models\TrainerFeatureOverride;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Report builders. Scope always comes from the profile the caller passes, which controllers take from the signed-in user.
 * Money is integer minor units; every section carries its own definition.
 */
class Reports
{
    private const ELIGIBLE = ['completed', 'partial', 'skipped', 'missed'];

    private Carbon $start;

    private Carbon $end;

    public function __construct(public string $from, public string $to, public string $timezone)
    {
        $this->start = Carbon::parse($from, $timezone)->startOfDay()->utc();
        $this->end = Carbon::parse($to, $timezone)->endOfDay()->utc();
    }

    private function wrap(string $scope, array $summary, array $sections, array $locked = []): array
    {
        return [
            'from' => $this->from, 'to' => $this->to, 'timezone' => $this->timezone, 'generated_at' => now()->toIso8601String(),
            'scope' => $scope, 'summary' => $summary, 'sections' => $sections, 'locked' => $locked,
        ];
    }

    private static function section(string $key, string $title, string $definition, array $columns, iterable $rows): array
    {
        return [
            'key' => $key, 'title' => $title, 'definition' => $definition,
            'columns' => array_map(fn ($c) => ['key' => $c[0], 'label' => $c[1], 'type' => $c[2] ?? 'text'], $columns),
            'rows' => collect($rows)->values()->all(),
        ];
    }

    private static function stat(string $label, mixed $value, string $definition, string $type = 'int', ?string $currency = null): array
    {
        return compact('label', 'value', 'type', 'definition', 'currency');
    }

    /** One money stat per currency; a single zero when there is nothing. */
    private static function moneyStats(string $label, Collection $totals, string $definition): array
    {
        if ($totals->isEmpty()) {
            $totals = collect(['NPR' => 0]);
        }

        return $totals->map(fn ($v, $currency) => self::stat($label, (int) $v, $definition, 'money', $currency))->values()->all();
    }

    private static function ratio(int $part, int $whole): string
    {
        return $whole ? round($part * 100 / $whole)."% ($part of $whole)" : 'No data';
    }

    private function inRange($query, string $column = 'created_at')
    {
        return $query->whereBetween($column, [$this->start, $this->end]);
    }

    private function dates($query, string $column)
    {
        return $query->whereDate($column, '>=', $this->from)->whereDate($column, '<=', $this->to);
    }

    private function exerciseRows(Collection $workouts, ?Collection $names = null): array
    {
        $rows = [];
        foreach ($workouts as $w) {
            foreach ($w->exercises as $i => $exercise) {
                foreach ($w->logs->where('exercise_index', $i)->where('status', 'completed')->groupBy(fn ($l) => (string) $l->load_unit) as $unit => $logs) {
                    $key = "{$w->client_id}|{$exercise['name']}|$unit";
                    $rows[$key] ??= ['client' => $names?->get($w->client_id), 'exercise' => $exercise['name'], 'sessions' => [], 'sets' => 0, 'reps' => 0, 'top_load' => null, 'unit' => $unit ?: null];
                    $rows[$key]['sessions'][$w->id] = true;
                    $rows[$key]['sets'] += $logs->count();
                    $rows[$key]['reps'] += (int) $logs->sum('reps');
                    if (($max = $logs->max('load')) !== null) {
                        $rows[$key]['top_load'] = max((float) $max, $rows[$key]['top_load'] ?? 0);
                    }
                }
            }
        }

        return array_map(fn ($r) => ['sessions' => count($r['sessions'])] + $r, array_values($rows));
    }

    private const EXERCISE_DEFINITION = 'Completed sets from workouts scheduled in the range, grouped by exercise and load unit. Top load is the heaviest logged set; units are never converted.';

    public function trainer(TrainerProfile $t, bool $advanced): array
    {
        $rels = Relationship::with('client.user:id,name')->where('trainer_id', $t->id)->whereIn('status', ['active', 'ended'])->get();
        $active = $rels->where('status', 'active');
        $relName = $rels->mapWithKeys(fn ($r) => [$r->id => $r->client->user->name]);
        $clientName = $active->mapWithKeys(fn ($r) => [$r->client_id => $r->client->user->name]);
        $relIds = $rels->pluck('id');
        $activeIds = $active->pluck('id');

        // Coaching data: active connections only.
        $workouts = $this->dates(Workout::with('logs')->whereIn('relationship_id', $activeIds), 'scheduled_date')
            ->where('status', '!=', 'cancelled')->orderBy('scheduled_date')->get();
        $sessions = $this->inRange(Appointment::where('trainer_id', $t->id)->whereIn('relationship_id', $activeIds), 'starts_at')->get();
        $meals = $this->dates(Meal::whereIn('client_id', $active->where('share_nutrition', true)->pluck('client_id')), 'eaten_on')->get()->groupBy('client_id');
        $packages = ClientPackage::with('ledger')->whereIn('relationship_id', $activeIds)->orderBy('expires_at')->get();

        $clients = $active->map(function ($r) use ($workouts, $sessions, $meals, $packages) {
            $w = $workouts->where('relationship_id', $r->id);
            $s = $sessions->where('relationship_id', $r->id);
            $mine = $packages->where('relationship_id', $r->id)->filter(fn ($p) => $p->expires_at->isFuture());
            $food = $meals->get($r->client_id);

            return [
                'id' => $r->id, 'client' => $r->client->user->name, 'connected' => $r->started_at?->toIso8601String(), 'assigned' => $w->count(),
                'completed' => $w->where('status', 'completed')->count(), 'partial' => $w->where('status', 'partial')->count(),
                'missed' => $w->where('status', 'missed')->count(), 'attended' => $s->where('status', 'completed')->count(),
                'no_show' => $s->where('status', 'no_show')->count(),
                'meal_days' => $r->share_nutrition ? (string) ($food?->map(fn ($m) => Carbon::parse($m->eaten_on)->toDateString())->unique()->count() ?? 0) : 'Not shared',
                'credits' => (int) $mine->sum(fn ($p) => $p->ledger->sum('delta')),
                'next_expiry' => $mine->first()?->expires_at->toIso8601String(),
            ];
        });

        $payments = $this->inRange(Payment::whereIn('invoice_id', ClientInvoice::whereIn('relationship_id', $relIds)->select('id')))->get();
        $reversals = $this->inRange(PaymentReversal::where('trainer_id', $t->id))->get();
        $invoices = ClientInvoice::whereIn('relationship_id', $relIds)->get()->keyBy('id');
        $money = $payments->map(fn ($p) => [
            'date' => $p->created_at->toIso8601String(), 'number' => $p->receipt_number, 'kind' => 'Receipt',
            'client' => $relName[$invoices[$p->invoice_id]->relationship_id] ?? '', 'amount' => (int) $p->amount_minor, 'currency' => $invoices[$p->invoice_id]->currency,
        ])->concat($reversals->map(fn ($r) => [
            'date' => $r->created_at->toIso8601String(), 'number' => $r->number, 'kind' => ucfirst($r->type),
            'client' => $relName[$invoices[$r->invoice_id]->relationship_id] ?? '', 'amount' => -(int) $r->amount_minor, 'currency' => $r->currency,
        ]))->sortByDesc('date');

        $open = $invoices->whereIn('status', ['issued', 'partially_paid']);
        $statements = CommissionStatement::where('trainer_id', $t->id)->orderByDesc('id')->get();

        $completed = $workouts->where('status', 'completed')->count();
        $eligible = $workouts->whereIn('status', self::ELIGIBLE)->count();
        $attended = $sessions->where('status', 'completed')->count();
        $noShow = $sessions->where('status', 'no_show')->count();

        $summary = array_merge([
            self::stat('Active trainees', $active->count(), 'Connections that are active right now.'),
            self::stat('Workout completion', self::ratio($completed, $eligible), 'Completed ÷ (completed, partial, skipped and missed) workouts scheduled in the range.', 'text'),
            self::stat('Missed workouts', $workouts->where('status', 'missed')->count(), 'Workouts scheduled in the range and marked missed.'),
            self::stat('Attendance', self::ratio($attended, $attended + $noShow), 'Attended ÷ (attended + no-show) sessions starting in the range. Cancelled sessions are excluded.', 'text'),
            self::stat('Pending payment proofs', PaymentProof::where('status', 'submitted')->whereIn('invoice_id', $invoices->keys())->count(), 'Proofs waiting for your check right now.'),
        ], self::moneyStats('Net received', $money->groupBy('currency')->map->sum('amount'), 'Verified receipts minus refunds and reversals recorded in the range. Money goes directly to you.'),
            self::moneyStats('Outstanding from trainees', $open->groupBy('currency')->map(fn ($g) => $g->sum(fn ($i) => $i->amount_minor - $i->paid_minor)), 'Unpaid balance of open invoices right now.'));

        $sections = [
            self::section('clients', 'Trainee status', 'Active trainees. Workouts by scheduled date and sessions by start time within the range; meal days only where the trainee shares food; credits and expiry are current.', [
                ['client', 'Trainee'], ['connected', 'Connected', 'datetime'], ['assigned', 'Assigned', 'int'], ['completed', 'Completed', 'int'], ['partial', 'Partial', 'int'],
                ['missed', 'Missed', 'int'], ['attended', 'Attended', 'int'], ['no_show', 'No-show', 'int'], ['meal_days', 'Days with food logged'],
                ['credits', 'Credits', 'int'], ['next_expiry', 'Next expiry', 'datetime'],
            ], $clients),
            self::section('upcoming', 'Upcoming appointments', 'Requested and confirmed sessions from now on (not limited by the date range).', [
                ['starts_at', 'Starts', 'datetime'], ['client', 'Trainee'], ['mode', 'Mode'], ['status', 'Status'],
            ], Appointment::where('trainer_id', $t->id)->whereIn('relationship_id', $activeIds)->whereIn('status', ['requested', 'confirmed'])
                ->where('starts_at', '>=', now())->orderBy('starts_at')->limit(100)->get()
                ->map(fn ($a) => ['starts_at' => Carbon::parse($a->starts_at)->toIso8601String(), 'client' => $relName[$a->relationship_id], 'mode' => str_replace('_', ' ', $a->mode), 'status' => $a->status])),
            self::section('payments', 'Receipts, refunds and reversals', 'Recorded in the range. Refunds and reversals are negative.', [
                ['date', 'Recorded', 'datetime'], ['number', 'Number'], ['kind', 'Type'], ['client', 'Trainee'], ['amount', 'Amount', 'money'],
            ], $money),
            self::section('outstanding', 'Outstanding trainee invoices', 'Open invoices with a balance, as of now. Age is days since the invoice was issued.', [
                ['number', 'Invoice'], ['client', 'Trainee'], ['total', 'Total', 'money'], ['paid', 'Received', 'money'], ['due', 'Outstanding', 'money'], ['age', 'Age (days)', 'int'],
            ], $open->sortBy('created_at')->map(fn ($i) => [
                'number' => $i->number, 'client' => $relName[$i->relationship_id], 'total' => (int) $i->amount_minor, 'paid' => (int) $i->paid_minor,
                'due' => $i->amount_minor - $i->paid_minor, 'age' => (int) $i->created_at->diffInDays(now()), 'currency' => $i->currency,
            ])),
            self::section('commission', 'Commission statements', 'All statements issued to you by Nexis.', [
                ['number', 'Statement'], ['period', 'Period'], ['amount', 'Amount', 'money'], ['status', 'Status'], ['due_on', 'Due', 'date'],
            ], $statements->map(fn ($s) => [
                'number' => $s->number, 'period' => $s->period_start->toDateString().' to '.$s->period_end->toDateString(),
                'amount' => (int) $s->amount_minor, 'currency' => $s->currency, 'status' => $s->status, 'due_on' => $s->due_on->toDateString(),
            ])),
            self::section('plan_billing', 'Nexis plan billing', 'Invoices from Nexis to you, issued in the range.', [
                ['date', 'Issued', 'datetime'], ['number', 'Invoice'], ['amount', 'Amount', 'money'], ['status', 'Status'], ['paid_at', 'Paid', 'datetime'],
            ], $this->inRange(PlatformInvoice::where('trainer_id', $t->id))->latest()->get()->map(fn ($i) => [
                'date' => $i->created_at->toIso8601String(), 'number' => $i->number, 'amount' => (int) $i->amount_minor, 'currency' => $i->currency,
                'status' => $i->status, 'paid_at' => $i->paid_at?->toIso8601String(),
            ])),
            self::section('packages', 'Packages and credits', 'Current packages of active trainees. Credits are the sum of the credit ledger.', [
                ['client', 'Trainee'], ['package', 'Package'], ['credits', 'Credits left', 'int'], ['starts_at', 'Started', 'datetime'], ['expires_at', 'Expires', 'datetime'], ['state', 'State'],
            ], $packages->map(fn ($p) => [
                'client' => $relName[$p->relationship_id], 'package' => $p->name, 'credits' => (int) $p->ledger->sum('delta'),
                'starts_at' => $p->starts_at->toIso8601String(), 'expires_at' => $p->expires_at->toIso8601String(),
                'state' => $p->expires_at->isFuture() ? 'current' : 'expired',
            ])),
        ];

        $locked = [];
        if ($advanced) {
            $sections[] = self::section('exercises', 'Exercise results', self::EXERCISE_DEFINITION, [
                ['client', 'Trainee'], ['exercise', 'Exercise'], ['sessions', 'Sessions', 'int'], ['sets', 'Sets', 'int'], ['reps', 'Reps', 'int'], ['top_load', 'Top load', 'int'], ['unit', 'Unit'],
            ], $this->exerciseRows($workouts, $clientName));
            $sharing = $active->where('share_progress', true)->pluck('client_id');
            $sections[] = self::section('progress', 'Measurement changes', 'First and latest value in the range per metric and unit, only for trainees who share progress. Units are never converted.', [
                ['client', 'Trainee'], ['metric', 'Metric'], ['unit', 'Unit'], ['first_on', 'First on', 'date'], ['first', 'First', 'int'], ['last_on', 'Latest on', 'date'], ['last', 'Latest', 'int'], ['change', 'Change', 'int'],
            ], $this->dates(Measurement::whereIn('client_id', $sharing), 'measured_on')->orderBy('measured_on')->orderBy('id')->get()
                ->groupBy(fn ($m) => "{$m->client_id}|{$m->metric}|{$m->unit}")->map(function ($g) use ($clientName) {
                    [$a, $b] = [$g->first(), $g->last()];

                    return [
                        'client' => $clientName[$a->client_id], 'metric' => $a->metric, 'unit' => $a->unit,
                        'first_on' => Carbon::parse($a->measured_on)->toDateString(), 'first' => (float) $a->value,
                        'last_on' => Carbon::parse($b->measured_on)->toDateString(), 'last' => (float) $b->value,
                        'change' => $g->count() > 1 ? round($b->value - $a->value, 2) : null,
                    ];
                }));
        } else {
            $locked[] = ['title' => 'Exercise results and measurement changes', 'reason' => 'Advanced reports are not included for your account.'];
        }

        return $this->wrap('Your coaching workspace. Coaching data covers active trainees only; money records include past trainees.', $summary, $sections, $locked);
    }

    public function client(ClientProfile $c): array
    {
        $rels = Relationship::with('trainer:id,display_name')->where('client_id', $c->id)->get()->keyBy('id');
        $workouts = $this->dates(Workout::with('logs')->where('client_id', $c->id), 'scheduled_date')->orderBy('scheduled_date')->get();
        $sessions = $this->inRange(Appointment::whereIn('relationship_id', $rels->keys()), 'starts_at')->orderBy('starts_at')->get();
        $meals = $this->dates(Meal::where('client_id', $c->id), 'eaten_on')->orderBy('eaten_on')->get();
        $invoices = ClientInvoice::whereIn('relationship_id', $rels->keys())->get()->keyBy('id');
        $payments = $this->inRange(Payment::whereIn('invoice_id', $invoices->keys()))->get();
        $reversals = $this->inRange(PaymentReversal::whereIn('invoice_id', $invoices->keys()))->get();
        $money = $payments->map(fn ($p) => [
            'date' => $p->created_at->toIso8601String(), 'number' => $p->receipt_number, 'kind' => 'Receipt',
            'package' => $invoices[$p->invoice_id]->terms['name'], 'amount' => (int) $p->amount_minor, 'currency' => $invoices[$p->invoice_id]->currency,
        ])->concat($reversals->map(fn ($r) => [
            'date' => $r->created_at->toIso8601String(), 'number' => $r->number, 'kind' => ucfirst($r->type),
            'package' => $invoices[$r->invoice_id]->terms['name'], 'amount' => -(int) $r->amount_minor, 'currency' => $r->currency,
        ]))->sortByDesc('date');

        $attended = $sessions->where('status', 'completed')->count();
        $noShow = $sessions->where('status', 'no_show')->count();

        $summary = array_merge([
            self::stat('Workout completion', self::ratio($workouts->where('status', 'completed')->count(), $workouts->whereIn('status', self::ELIGIBLE)->count()),
                'Completed ÷ (completed, partial, skipped and missed) workouts scheduled in the range.', 'text'),
            self::stat('Attendance', self::ratio($attended, $attended + $noShow), 'Attended ÷ (attended + no-show) sessions in the range.', 'text'),
            self::stat('Days with food logged', $meals->map(fn ($m) => Carbon::parse($m->eaten_on)->toDateString())->unique()->count(), 'Distinct days with at least one meal. Days without entries are not treated as zero intake.'),
        ], self::moneyStats('Paid to trainers', $money->groupBy('currency')->map->sum('amount'), 'Verified receipts minus refunds and reversals recorded in the range.'));

        $sum = fn (array $items, string $key) => ($v = collect($items)->pluck($key)->filter(fn ($x) => $x !== null))->isEmpty() ? null : round($v->sum(), 1);

        return $this->wrap('Your own records, across every trainer you have connected with.', $summary, [
            self::section('workouts', 'Workouts', 'Workouts scheduled in the range.', [
                ['date', 'Scheduled', 'date'], ['title', 'Workout'], ['status', 'Status'], ['sets', 'Sets logged', 'int'], ['completed_at', 'Completed', 'datetime'],
            ], $workouts->map(fn ($w) => [
                'date' => $w->scheduled_date->toDateString(), 'title' => $w->title, 'status' => $w->status,
                'sets' => $w->logs->where('status', 'completed')->count(), 'completed_at' => $w->completed_at?->toIso8601String(),
            ])),
            self::section('exercises', 'Exercise results', self::EXERCISE_DEFINITION, [
                ['exercise', 'Exercise'], ['sessions', 'Sessions', 'int'], ['sets', 'Sets', 'int'], ['reps', 'Reps', 'int'], ['top_load', 'Top load', 'int'], ['unit', 'Unit'],
            ], $this->exerciseRows($workouts)),
            self::section('attendance', 'Appointments and attendance', 'Sessions starting in the range.', [
                ['starts_at', 'Starts', 'datetime'], ['trainer', 'Trainer'], ['mode', 'Mode'], ['status', 'Status'],
            ], $sessions->map(fn ($a) => [
                'starts_at' => Carbon::parse($a->starts_at)->toIso8601String(), 'trainer' => $rels[$a->relationship_id]->trainer->display_name,
                'mode' => str_replace('_', ' ', $a->mode), 'status' => str_replace('_', ' ', $a->status),
            ])),
            self::section('meals', 'Food log', 'Estimates saved when each meal was logged. Blank means the nutrient was not recorded.', [
                ['date', 'Date', 'date'], ['meal', 'Meal'], ['foods', 'Foods'], ['kcal', 'kcal', 'int'], ['protein', 'Protein (g)', 'int'], ['carbs', 'Carbs (g)', 'int'], ['fat', 'Fat (g)', 'int'],
            ], $meals->map(fn ($m) => [
                'date' => Carbon::parse($m->eaten_on)->toDateString(), 'meal' => $m->meal_type,
                'foods' => collect($m->items)->map(fn ($i) => "{$i['name']} × {$i['servings']}")->implode('; '),
                'kcal' => $sum($m->items, 'kcal'), 'protein' => $sum($m->items, 'protein_g'), 'carbs' => $sum($m->items, 'carbs_g'), 'fat' => $sum($m->items, 'fat_g'),
            ])),
            self::section('measurements', 'Measurements', 'Values as you recorded them; units are never converted.', [
                ['date', 'Date', 'date'], ['metric', 'Metric'], ['value', 'Value', 'int'], ['unit', 'Unit'],
            ], $this->dates(Measurement::where('client_id', $c->id), 'measured_on')->orderBy('measured_on')->get()->map(fn ($m) => [
                'date' => Carbon::parse($m->measured_on)->toDateString(), 'metric' => $m->metric, 'value' => (float) $m->value, 'unit' => $m->unit,
            ])),
            self::section('goals', 'Goal timeline', 'All your goals (not limited by the date range).', [
                ['created', 'Set on', 'datetime'], ['title', 'Goal'], ['target', 'Target date', 'date'], ['status', 'Status'], ['updated', 'Last change', 'datetime'],
            ], Goal::where('client_id', $c->id)->orderBy('created_at')->get()->map(fn ($g) => [
                'created' => $g->created_at->toIso8601String(), 'title' => $g->title,
                'target' => $g->target_date ? Carbon::parse($g->target_date)->toDateString() : null, 'status' => $g->status, 'updated' => $g->updated_at->toIso8601String(),
            ])),
            self::section('checkins', 'Check-ins', 'Scores from 1 to 5 as you entered them.', [
                ['date', 'Date', 'date'], ['energy', 'Energy', 'int'], ['soreness', 'Soreness', 'int'], ['sleep', 'Sleep', 'int'], ['pain', 'Pain reported'], ['notes', 'Notes'],
            ], $this->dates(Checkin::whereIn('relationship_id', $rels->keys()), 'checked_on')->orderBy('checked_on')->get()->map(fn ($k) => [
                'date' => Carbon::parse($k->checked_on)->toDateString(), 'energy' => $k->energy, 'soreness' => $k->soreness, 'sleep' => $k->sleep,
                'pain' => $k->pain_flag ? 'Yes' : 'No', 'notes' => $k->notes,
            ])),
            self::section('packages', 'Package credits', 'All your packages. Credits are the sum of the credit ledger.', [
                ['package', 'Package'], ['credits', 'Credits left', 'int'], ['starts_at', 'Started', 'datetime'], ['expires_at', 'Expires', 'datetime'],
            ], ClientPackage::with('ledger')->whereIn('relationship_id', $rels->keys())->orderByDesc('starts_at')->get()->map(fn ($p) => [
                'package' => $p->name, 'credits' => (int) $p->ledger->sum('delta'),
                'starts_at' => $p->starts_at->toIso8601String(), 'expires_at' => $p->expires_at->toIso8601String(),
            ])),
            self::section('receipts', 'Receipts and refunds', 'Recorded in the range. Refunds and reversals are negative.', [
                ['date', 'Recorded', 'datetime'], ['number', 'Number'], ['kind', 'Type'], ['package', 'Package'], ['amount', 'Amount', 'money'],
            ], $money),
        ]);
    }

    /** Aggregates and billing metadata only: no client health, food or message content. */
    public function admin(): array
    {
        $names = TrainerProfile::pluck('display_name', 'id');
        $signups = $this->inRange(User::query())->selectRaw('role, count(*) as total')->groupBy('role')->pluck('total', 'role');
        $paid = $this->inRange(PlatformInvoice::where('status', 'paid'), 'paid_at')->get();
        $plans = TrainerSubscription::whereIn('id', $paid->pluck('subscription_id'))->get()->keyBy('id');
        $entries = $this->inRange(CommissionEntry::query())->get();
        $settled = $this->inRange(CommissionStatement::where('status', 'settled'), 'settled_at')->get();
        $open = CommissionStatement::whereIn('status', ['issued', 'submitted'])->get();
        $unbilled = Commissions::unbilled();
        $operational = TrainerProfile::with('user')->where('review_state', 'approved')->get()->filter(fn ($t) => Access::operational($t))->count();

        $summary = array_merge([
            self::stat('New trainers', (int) ($signups['trainer'] ?? 0), 'Trainer accounts created in the range.'),
            self::stat('New trainees', (int) ($signups['client'] ?? 0), 'Trainee accounts created in the range.'),
            self::stat('Operating trainers', $operational, 'Approved trainers with a live or grace-period plan right now.'),
            self::stat('Connected trainees', Relationship::where('status', 'active')->distinct()->count('client_id'), 'Distinct trainees with an active trainer right now.'),
            self::stat('Notifications created', $this->inRange(Notice::query())->count(), 'In-app notifications created in the range.'),
        ], self::moneyStats('Plan revenue', $paid->groupBy('currency')->map->sum('amount_minor'), 'Nexis invoices confirmed as paid in the range, including onboarding fees.'),
            self::moneyStats('Commission accrued', $entries->groupBy('currency')->map->sum('amount_minor'), 'Accruals minus refund adjustments recorded in the range.'),
            self::moneyStats('Commission settled', $settled->groupBy('currency')->map->sum('amount_minor'), 'Statements confirmed in the range.'),
            self::moneyStats('Commission outstanding', $open->groupBy('currency')->map->sum('amount_minor'), 'Issued statements not yet confirmed, right now.'));

        $trainerIds = $entries->pluck('trainer_id')->concat($settled->pluck('trainer_id'))->concat($open->pluck('trainer_id'))->concat($unbilled->pluck('trainer_id'))->unique();
        $currencies = $entries->concat($settled)->concat($open)->pluck('currency')->concat($unbilled->pluck('currency'))->unique();
        $commission = [];
        foreach ($trainerIds as $id) {
            foreach ($currencies as $currency) {
                $mine = fn (Collection $c, string $column = 'amount_minor') => (int) $c->where('trainer_id', $id)->where('currency', $currency)->sum($column);
                $row = ['trainer' => $names[$id] ?? '', 'currency' => $currency, 'accrued' => $mine($entries), 'settled' => $mine($settled), 'outstanding' => $mine($open), 'unbilled' => $mine($unbilled)];
                if ($row['accrued'] || $row['settled'] || $row['outstanding'] || $row['unbilled']) {
                    $commission[] = $row;
                }
            }
        }

        $included = PlanFeature::where('enabled', true)->selectRaw('feature_id, count(*) as total')->groupBy('feature_id')->pluck('total', 'feature_id');
        $overrides = TrainerFeatureOverride::where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->get();

        return $this->wrap('Platform aggregates and billing records.', $summary, [
            self::section('revenue', 'Plan revenue', 'Paid Nexis invoices by plan, by payment confirmation date.', [
                ['plan', 'Plan'], ['invoices', 'Invoices', 'int'], ['amount', 'Amount', 'money'],
            ], $paid->groupBy(fn ($i) => ($plans[$i->subscription_id]->terms['name'] ?? 'Unknown')."|{$i->currency}")->map(fn ($g, $key) => [
                'plan' => explode('|', $key)[0], 'invoices' => $g->count(), 'amount' => (int) $g->sum('amount_minor'), 'currency' => $g->first()->currency,
            ])),
            self::section('commission', 'Commission receivables', 'Accrued and settled follow the date range; outstanding (on statements) and unbilled are current.', [
                ['trainer', 'Trainer'], ['accrued', 'Accrued', 'money'], ['settled', 'Settled', 'money'], ['outstanding', 'Outstanding', 'money'], ['unbilled', 'Unbilled', 'money'],
            ], $commission),
            self::section('renewals', 'Renewals due', 'Latest paid period per trainer ending within the next 30 days or already ended (not limited by the date range).', [
                ['trainer', 'Trainer'], ['plan', 'Plan'], ['ends_at', 'Period ends', 'datetime'], ['invoice', 'Renewal invoice'],
            ], TrainerSubscription::whereIn('state', ['active', 'trial'])->whereNotNull('ends_at')->orderByDesc('ends_at')->get()->unique('trainer_id')
                ->filter(fn ($s) => $s->ends_at->lte(now()->addDays(30)))->sortBy('ends_at')->map(fn ($s) => [
                    'trainer' => $names[$s->trainer_id] ?? '', 'plan' => $s->terms['name'] ?? '', 'ends_at' => $s->ends_at->toIso8601String(),
                    'invoice' => PlatformInvoice::where('renews_subscription_id', $s->id)->value('status') ?? 'not issued',
                ])),
            self::section('modules', 'Module availability', 'Current configuration of released modules. This is entitlement, not measured usage or cost.', [
                ['module', 'Module'], ['global', 'Global switch'], ['plans', 'Plans including', 'int'], ['on', 'Trainer overrides on', 'int'], ['off', 'Trainer overrides off', 'int'],
            ], Feature::where('released', true)->orderBy('key')->get()->map(fn ($f) => [
                'module' => $f->key, 'global' => $f->global_enabled ? 'on' : 'off', 'plans' => (int) ($included[$f->id] ?? 0),
                'on' => $overrides->where('feature_id', $f->id)->where('state', 'enable')->count(),
                'off' => $overrides->where('feature_id', $f->id)->where('state', 'disable')->count(),
            ])),
            self::section('actions', 'Audited actions', 'Audit events recorded in the range, by action.', [
                ['action', 'Action'], ['count', 'Count', 'int'],
            ], $this->inRange(AuditEvent::query())->selectRaw('action, count(*) as total')->groupBy('action')->orderByDesc('total')->get()
                ->map(fn ($a) => ['action' => $a->action, 'count' => (int) $a->total])),
        ]);
    }

    /** CSV with the range, timezone and definition ahead of the data. */
    public function csv(array $section): string
    {
        $out = fopen('php://temp', 'r+');
        $write = fn (array $row) => fputcsv($out, array_map(self::safeCell(...), $row), ',', '"', '');
        $money = collect($section['columns'])->contains('type', 'money');

        $write(['Report', $section['title']]);
        $write(['From', $this->from]);
        $write(['To', $this->to]);
        $write(['Timezone', $this->timezone]);
        $write(['Definition', $section['definition']]);
        $write([]);
        $write(array_merge(array_column($section['columns'], 'label'), $money ? ['Currency'] : []));
        foreach ($section['rows'] as $row) {
            $line = [];
            foreach ($section['columns'] as $col) {
                $v = $row[$col['key']] ?? null;
                $line[] = match (true) {
                    $v === null => '',
                    $col['type'] === 'money' => number_format($v / 100, 2, '.', ''),
                    $col['type'] === 'datetime' => Carbon::parse($v)->setTimezone($this->timezone)->format('Y-m-d H:i'),
                    default => (string) $v,
                };
            }
            $write($money ? [...$line, $row['currency']] : $line);
        }
        rewind($out);

        return "\xEF\xBB\xBF".stream_get_contents($out);
    }

    /** Spreadsheet formula injection: text starting with a formula character is quoted as text. */
    private static function safeCell(mixed $value): string
    {
        $value = (string) $value;

        return $value !== '' && ! is_numeric($value) && str_contains("=+-@\t\r", $value[0]) ? "'".$value : $value;
    }
}
