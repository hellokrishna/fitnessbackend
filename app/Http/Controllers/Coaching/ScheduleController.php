<?php

namespace App\Http\Controllers\Coaching;

use App\Domain\Access;
use App\Domain\Billing;
use App\Domain\CoachingScope;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\AppointmentSeries;
use App\Models\AttendanceCheckin;
use App\Models\AvailabilityException;
use App\Models\Relationship;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Recurring sessions, trainer leave and client self check-in. */
class ScheduleController extends Controller
{
    private const RECURRING = 'schedule.recurring_appointments';

    private const CHECKIN = 'attendance.client_checkin';

    private const CHECKIN_OPENS_MINUTES = 30;

    // ---- recurring appointments ----

    public function createSeries(Request $request)
    {
        $data = $request->validate([
            'relationship_id' => 'required|string', 'starts_at' => 'required|date|after:now', 'minutes' => 'required|integer|between:15,240',
            'mode' => 'required|in:in_person,online', 'note' => 'nullable|string|max:255',
            'frequency' => 'required|in:weekly,biweekly', 'occurrences' => 'required|integer|between:2,52', 'skip_conflicts' => 'boolean',
        ]);
        $rel = CoachingScope::trainerClient($request->user(), $data['relationship_id'], self::RECURRING);
        $trainer = $rel->trainer;

        return DB::transaction(function () use ($request, $data, $rel, $trainer) {
            $trainer->newQuery()->lockForUpdate()->find($trainer->id); // serialises bookings per trainer
            // Repeat on the trainer's wall-clock time so daylight saving does not move the session.
            $first = Carbon::parse($data['starts_at'])->setTimezone($trainer->timezone);
            $free = [];
            $conflicts = [];
            for ($i = 0; $i < $data['occurrences']; $i++) {
                $start = $first->copy()->addWeeks($i * ($data['frequency'] === 'biweekly' ? 2 : 1))->utc();
                $end = $start->copy()->addMinutes((int) $data['minutes']);
                $taken = Appointment::where('trainer_id', $trainer->id)->whereIn('status', ['requested', 'confirmed'])
                    ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists();
                $leave = CoachingScope::onLeave($trainer, $start, $end);
                if ($taken || $leave) {
                    $conflicts[] = $start->copy()->setTimezone($trainer->timezone)->format('D j M Y H:i').($leave ? ' (leave)' : ' (already booked)');
                } else {
                    $free[] = [$start, $end];
                }
            }
            if ($conflicts && (empty($data['skip_conflicts']) || ! $free)) {
                throw ValidationException::withMessages(['conflicts' => ['Nothing was booked. Clashing sessions: '.implode(', ', $conflicts).'.']]);
            }
            $series = AppointmentSeries::create(['relationship_id' => $rel->id, 'frequency' => $data['frequency'], 'occurrences' => count($free)]);
            foreach ($free as [$start, $end]) {
                Appointment::create([
                    'relationship_id' => $rel->id, 'trainer_id' => $trainer->id, 'starts_at' => $start, 'ends_at' => $end,
                    'mode' => $data['mode'], 'note' => $data['note'] ?? null, 'status' => 'confirmed', 'series_id' => $series->id,
                ]);
            }
            Access::audit($request->user(), 'appointment_series.created', $series, ['count' => count($free)]);
            Access::notify($rel->client->user_id, count($free).' recurring sessions were booked', '/client/today');

            return response()->json(['series_id' => $series->id, 'created' => count($free), 'skipped' => $conflicts], 201);
        });
    }

    public function series(Request $request)
    {
        $trainer = Access::trainer($request->user());
        $rels = Relationship::with('client.user:id,name')->where('trainer_id', $trainer->id)->where('status', 'active')->get()->keyBy('id');

        return AppointmentSeries::whereIn('relationship_id', $rels->keys())->latest()->get()->map(function ($series) use ($rels) {
            $upcoming = Appointment::where('series_id', $series->id)->whereIn('status', ['requested', 'confirmed'])
                ->where('starts_at', '>', now())->orderBy('starts_at')->get(['id', 'starts_at', 'status']);

            return ['id' => $series->id, 'client' => $rels[$series->relationship_id]->client->user->name, 'frequency' => $series->frequency, 'upcoming' => $upcoming];
        })->filter(fn ($s) => $s['upcoming']->isNotEmpty())->values();
    }

    /** Cancels the chosen occurrence and every later one. Single occurrences use the normal appointment cancel. */
    public function cancelSeries(Request $request, string $id)
    {
        $user = $request->user();
        $series = AppointmentSeries::findOrFail($id);
        $rel = Access::relationship($user, $series->relationship_id, true);
        $data = $request->validate(['from_appointment_id' => 'required|string']);
        $from = Appointment::where('series_id', $series->id)->findOrFail($data['from_appointment_id']);
        $count = Appointment::where('series_id', $series->id)->whereIn('status', ['requested', 'confirmed'])
            ->where('starts_at', '>=', $from->starts_at)->where('starts_at', '>', now())->update(['status' => 'cancelled']);
        Access::audit($user, 'appointment_series.cancelled', $series, ['count' => $count]);
        if ($count) {
            Access::notify($user->role === 'trainer' ? $rel->client->user_id : $rel->trainer->user_id, $user->role === 'trainer' ? "$count recurring sessions were cancelled" : "{$user->name} cancelled $count recurring sessions",
                $user->role === 'trainer' ? '/client/calendar' : '/trainer/calendar');
        }

        return ['cancelled' => $count];
    }

    // ---- leave ----

    public function leave(Request $request)
    {
        $trainer = Access::trainer($request->user());

        return AvailabilityException::where('trainer_id', $trainer->id)->whereDate('ends_on', '>=', now($trainer->timezone)->toDateString())
            ->orderBy('starts_on')->get();
    }

    public function addLeave(Request $request)
    {
        $trainer = Access::trainer($request->user());
        $data = $request->validate([
            'starts_on' => 'required|date_format:Y-m-d|after_or_equal:yesterday', 'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on',
            'reason' => 'nullable|string|max:200',
        ]);
        $leave = AvailabilityException::create($data + ['trainer_id' => $trainer->id]);
        // Existing bookings are reported, never cancelled automatically.
        $from = Carbon::parse($data['starts_on'], $trainer->timezone)->startOfDay()->utc();
        $to = Carbon::parse($data['ends_on'], $trainer->timezone)->endOfDay()->utc();
        $affected = Appointment::where('trainer_id', $trainer->id)->whereIn('status', ['requested', 'confirmed'])
            ->where('starts_at', '<=', $to)->where('ends_at', '>', $from)->count();

        return response()->json(['leave' => $leave, 'affected' => $affected], 201);
    }

    public function deleteLeave(Request $request, string $id)
    {
        AvailabilityException::where('trainer_id', Access::trainer($request->user())->id)->findOrFail($id)->delete();

        return response()->noContent();
    }

    // ---- sessions and self check-in ----

    public function clientSessions(Request $request)
    {
        $rel = CoachingScope::activeRelationship($request->user());
        if (! $rel) {
            return ['sessions' => [], 'leave' => []];
        }
        $checkinOn = CoachingScope::enabled($rel->trainer, self::CHECKIN);
        $appointments = Appointment::where('relationship_id', $rel->id)->whereIn('status', ['requested', 'confirmed'])
            ->where('ends_at', '>=', now())->orderBy('starts_at')->limit(12)->get();
        $checkins = AttendanceCheckin::whereIn('appointment_id', $appointments->pluck('id'))->get()->keyBy('appointment_id');

        return [
            'sessions' => $appointments->map(fn ($a) => [
                'id' => $a->id, 'starts_at' => $a->starts_at, 'status' => $a->status, 'mode' => $a->mode, 'series_id' => $a->series_id,
                'checkin' => $checkins->get($a->id)?->status,
                'can_check_in' => $checkinOn && $a->status === 'confirmed' && ! $checkins->has($a->id)
                    && now()->gte($a->starts_at->copy()->subMinutes(self::CHECKIN_OPENS_MINUTES)),
            ]),
            'leave' => AvailabilityException::where('trainer_id', $rel->trainer_id)->whereDate('ends_on', '>=', now($rel->trainer->timezone)->toDateString())
                ->orderBy('starts_on')->limit(5)->get(['starts_on', 'ends_on']),
        ];
    }

    public function checkIn(Request $request, string $id)
    {
        $rel = CoachingScope::clientFeature($request->user(), self::CHECKIN);
        $appointment = Appointment::where('relationship_id', $rel->id)->findOrFail($id);
        abort_unless($appointment->status === 'confirmed', 409, 'Only a confirmed session can be checked in.');
        abort_unless(now()->gte($appointment->starts_at->copy()->subMinutes(self::CHECKIN_OPENS_MINUTES)) && now()->lte($appointment->ends_at),
            409, 'Check-in opens 30 minutes before the session and closes when it ends.');
        $checkin = AttendanceCheckin::firstOrCreate(['appointment_id' => $appointment->id], ['checked_in_at' => now(), 'status' => 'pending']);
        if ($checkin->wasRecentlyCreated) {
            Access::audit($request->user(), 'attendance.self_checkin', $appointment);
            Access::notify($rel->trainer->user_id, "{$request->user()->name} checked in and awaits confirmation", '/trainer/calendar');
        }

        return $checkin;
    }

    public function pendingCheckins(Request $request)
    {
        $trainer = Access::trainer($request->user());

        return AttendanceCheckin::with('appointment.relationship.client.user:id,name')->where('status', 'pending')
            ->whereHas('appointment', fn ($q) => $q->where('trainer_id', $trainer->id)->where('status', 'confirmed')
                ->whereHas('relationship', fn ($r) => $r->where('status', 'active')))
            ->orderBy('checked_in_at')->get()->map(fn ($c) => [
                'id' => $c->id, 'checked_in_at' => $c->checked_in_at, 'starts_at' => $c->appointment->starts_at,
                'client' => $c->appointment->relationship->client->user->name,
            ]);
    }

    public function decideCheckin(Request $request, string $id)
    {
        $trainer = Access::trainer($request->user());
        $data = $request->validate(['decision' => 'required|in:confirm,reject', 'consume_credit' => 'boolean']);
        $checkin = AttendanceCheckin::whereHas('appointment', fn ($q) => $q->where('trainer_id', $trainer->id)
            ->whereHas('relationship', fn ($r) => $r->where('status', 'active')))->findOrFail($id);

        $charged = DB::transaction(function () use ($request, $checkin, $data) {
            $checkin = AttendanceCheckin::lockForUpdate()->find($checkin->id);
            $appointment = Appointment::lockForUpdate()->find($checkin->appointment_id);
            abort_unless($checkin->status === 'pending' && $appointment->status === 'confirmed', 409, 'This check-in has already been handled.');
            $confirm = $data['decision'] === 'confirm';
            abort_if($confirm && $appointment->starts_at->isFuture(), 409, 'Attendance cannot be recorded before the session starts.');
            $checkin->update(['status' => $confirm ? 'confirmed' : 'rejected', 'decided_by' => $request->user()->id, 'decided_at' => now()]);
            if (! $confirm) {
                return null;
            }
            $appointment->update(['status' => 'completed']);

            return ($data['consume_credit'] ?? false) ? Billing::consumeCredit($appointment) : null;
        });
        Access::audit($request->user(), "attendance.checkin_{$data['decision']}", $checkin);
        Access::notify($checkin->appointment->relationship->client->user_id,
            $data['decision'] === 'confirm' ? 'Your attendance was confirmed' : 'Your check-in was not confirmed', '/client/calendar');

        return $checkin->fresh()->toArray() + ['credit_consumed' => $charged];
    }
}
