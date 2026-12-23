<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Models\Appointment;
use App\Models\Assignment;
use App\Models\Checkin;
use App\Models\ClientInvoice;
use App\Models\ClientPackage;
use App\Models\CreditLedger;
use App\Models\Goal;
use App\Models\Meal;
use App\Models\Measurement;
use App\Models\Message;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\TrainerNote;
use App\Models\Workout;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** One ordered history for a trainer's active client. Consent flags are applied before anything is read. */
class TimelineController extends Controller
{
    private const TYPES = ['connection', 'workout', 'nutrition', 'checkin', 'progress', 'appointment', 'payment', 'note', 'message'];

    private const PER_PAGE = 50;

    public function show(Request $request, string $id)
    {
        $rel = Access::relationship($request->user(), $id, true);
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'type' => 'nullable|in:'.implode(',', self::TYPES), 'page' => 'nullable|integer|min:1',
        ]);
        $zone = $rel->trainer->timezone;
        $to = $data['to'] ?? now($zone)->toDateString();
        $from = $data['from'] ?? Carbon::parse($to)->subDays(89)->toDateString();
        abort_if($from > $to, 422, 'The start date must not be after the end date.');
        $start = Carbon::parse($from, $zone)->startOfDay()->utc();
        $end = Carbon::parse($to, $zone)->endOfDay()->utc();
        $wants = fn (string $type) => ! isset($data['type']) || $data['type'] === $type;
        $events = [];

        $add = function (string $type, $at, string $title, ?string $detail = null) use (&$events, $start, $end, $wants, $zone) {
            if (! $at || ! $wants($type)) {
                return;
            }
            // A plain calendar date (no time) is placed at local noon and shown as a date.
            $dateOnly = is_string($at) && strlen($at) === 10;
            $time = $dateOnly ? Carbon::parse($at, $zone)->setTime(12, 0)->utc() : Carbon::parse($at);
            if ($time->between($start, $end)) {
                $events[] = ['type' => $type, 'at' => $dateOnly ? $at : $time->toIso8601String(), 'sort' => $time->getTimestamp(), 'title' => $title, 'detail' => $detail];
            }
        };
        $date = fn ($value) => Carbon::parse($value)->toDateString();

        $add('connection', $rel->started_at, 'Connected with you');
        foreach (Assignment::where('relationship_id', $rel->id)->get() as $a) {
            $add('workout', $a->created_at, "Program assigned: {$a->name} (version {$a->program_version})", 'Starts '.$date($a->start_date));
        }

        foreach (Workout::with('logs')->where('relationship_id', $rel->id)->whereIn('status', ['completed', 'partial', 'skipped', 'missed'])->get() as $w) {
            $performance = [];
            foreach ($w->exercises as $i => $e) {
                $sets = $w->logs->where('exercise_index', $i)->where('status', 'completed')->sortBy('set_index')
                    ->map(fn ($l) => collect([
                        $l->reps !== null ? "{$l->reps} reps" : null, $l->load !== null ? (float) $l->load." {$l->load_unit}" : null,
                        $l->duration_seconds !== null ? "{$l->duration_seconds}s" : null, $l->distance_meters !== null ? "{$l->distance_meters} m" : null,
                    ])->filter()->implode(' @ '));
                if ($sets->isNotEmpty()) {
                    $performance[] = "{$e['name']}: ".$sets->implode(', ');
                }
            }
            if ($w->client_note) {
                $performance[] = "Trainee note: {$w->client_note}";
            }
            if ($w->trainer_review) {
                $performance[] = "Your feedback: {$w->trainer_review}";
            }
            $at = $w->completed_at ?? $date($w->scheduled_date);
            $add('workout', $at, "Workout {$w->status}: {$w->title}", implode("\n", $performance) ?: null);
        }

        if ($rel->share_nutrition) {
            foreach (Meal::where('client_id', $rel->client_id)->whereDate('eaten_on', '>=', $from)->whereDate('eaten_on', '<=', $to)->get() as $m) {
                $detail = collect($m->items)->map(fn ($i) => "{$i['name']} × {$i['servings']}")->implode(', ');
                $add('nutrition', $date($m->eaten_on), ucfirst($m->meal_type).' logged', $m->trainer_feedback ? "$detail\nYour feedback: {$m->trainer_feedback}" : $detail);
            }
        }

        foreach (Checkin::where('relationship_id', $rel->id)->get() as $c) {
            $add('checkin', $date($c->checked_on), $c->pain_flag ? 'Check-in: pain reported' : 'Check-in',
                'Energy '.($c->energy ?? '—').', soreness '.($c->soreness ?? '—').', sleep '.($c->sleep ?? '—').($c->notes ? "\n{$c->notes}" : ''));
        }

        if ($rel->share_progress) {
            foreach (Measurement::where('client_id', $rel->client_id)->get() as $m) {
                $add('progress', $date($m->measured_on), "Measurement: {$m->metric} ".(float) $m->value." {$m->unit}");
            }
            foreach (Goal::where('client_id', $rel->client_id)->get() as $g) {
                $add('progress', $g->created_at, "Goal set: {$g->title}", $g->target_date ? 'Target '.$date($g->target_date) : null);
                if ($g->status !== 'active') {
                    $add('progress', $g->updated_at, "Goal {$g->status}: {$g->title}");
                }
            }
        }

        foreach (Appointment::where('relationship_id', $rel->id)->get() as $a) {
            $label = ['completed' => 'attended', 'no_show' => 'missed (no-show)'][$a->status] ?? $a->status;
            $add('appointment', $a->starts_at, "Session $label", str_replace('_', ' ', $a->mode).($a->note ? " · {$a->note}" : ''));
        }

        $invoices = ClientInvoice::where('relationship_id', $rel->id)->get()->keyBy('id');
        $amount = fn (int $minor, string $currency) => "$currency ".number_format($minor / 100, 2);
        foreach ($invoices as $i) {
            $add('payment', $i->created_at, "Invoice {$i->number}: {$i->terms['name']}", $amount($i->amount_minor, $i->currency));
            $add('payment', $i->voided_at, "Invoice {$i->number} voided", $i->void_reason);
        }
        foreach (Payment::whereIn('invoice_id', $invoices->keys())->get() as $p) {
            $add('payment', $p->created_at, "Payment verified: {$p->receipt_number}", $amount($p->amount_minor, $invoices[$p->invoice_id]->currency));
        }
        foreach (PaymentReversal::whereIn('invoice_id', $invoices->keys())->get() as $r) {
            $add('payment', $r->created_at, ucfirst($r->type)." {$r->number}", $amount($r->amount_minor, $r->currency)." · {$r->reason}");
        }
        $packages = ClientPackage::where('relationship_id', $rel->id)->get()->keyBy('id');
        foreach (CreditLedger::whereIn('client_package_id', $packages->keys())->get() as $l) {
            $add('payment', $l->created_at, sprintf('Session credits %+d (%s)', $l->delta, $l->event), $packages[$l->client_package_id]->name);
        }

        foreach (TrainerNote::where('relationship_id', $rel->id)->get() as $n) {
            $add('note', $n->created_at, $n->shared ? 'Note shared with trainee' : 'Private note', $n->body);
        }

        // Message metadata only: counts per day, never the text.
        if ($wants('message')) {
            Message::where('relationship_id', $rel->id)->whereBetween('created_at', [$start, $end])->get(['created_at'])
                ->groupBy(fn ($m) => $m->created_at->copy()->setTimezone($zone)->toDateString())
                ->each(fn ($g, $d) => $add('message', $d, $g->count() === 1 ? '1 message exchanged' : "{$g->count()} messages exchanged"));
        }

        usort($events, fn ($a, $b) => $b['sort'] <=> $a['sort']);
        $page = (int) ($data['page'] ?? 1);

        return [
            'client' => $rel->client->user->name, 'from' => $from, 'to' => $to, 'timezone' => $zone, 'types' => self::TYPES,
            'withheld' => array_values(array_filter([$rel->share_nutrition ? null : 'nutrition', $rel->share_progress ? null : 'progress'])),
            'total' => count($events), 'page' => $page, 'last_page' => max(1, (int) ceil(count($events) / self::PER_PAGE)),
            'events' => array_map(fn ($e) => array_diff_key($e, ['sort' => 0]), array_slice($events, ($page - 1) * self::PER_PAGE, self::PER_PAGE)),
        ];
    }
}
