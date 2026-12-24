<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Billing;
use App\Domain\Entitlements\FeatureEvaluator;
use App\Models\Appointment;
use App\Models\AvailabilityRule;
use App\Models\ChatBlock;
use App\Models\ClientInvoice;
use App\Models\Meal;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\PaymentMethod;
use App\Models\PaymentProof;
use App\Models\Relationship;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Actions used by both sides of a relationship. Every query starts from the signed-in user's scope. */
class SharedController extends Controller
{
    private function relationshipIds(Request $request)
    {
        $user = $request->user();

        return $user->role === 'trainer'
            ? Relationship::where('trainer_id', Access::trainer($user)->id)->where('status', 'active')->pluck('id')
            : Relationship::where('client_id', Access::client($user)->id)->pluck('id');
    }

    // ---- messages ----

    public function threads(Request $request)
    {
        $user = $request->user();
        $ids = $this->relationshipIds($request);
        $blocks = ChatBlock::whereIn('relationship_id', $ids)->get()->groupBy('relationship_id');

        return Relationship::with(['client.user:id,name,photo_path', 'trainer:id,user_id,display_name', 'trainer.user:id,photo_path'])->whereIn('id', $ids)->get()
            ->map(fn ($r) => [
                'id' => $r->id, 'status' => $r->status,
                'name' => $user->role === 'trainer' ? $r->client->user->name : $r->trainer->display_name,
                'photo_url' => $user->role === 'trainer' ? $r->client->user->photoUrl() : $r->trainer->user->photoUrl(),
                'unread' => Message::where('relationship_id', $r->id)->where('sender_id', '!=', $user->id)->whereNull('read_at')->count(),
                'blocked' => $blocks->has($r->id),
                'blocked_by_me' => (bool) $blocks->get($r->id)?->contains('blocker_id', $user->id),
            ]);
    }

    public function messages(Request $request, string $id)
    {
        $rel = Access::relationship($request->user(), $id);
        Message::where('relationship_id', $rel->id)->where('sender_id', '!=', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        $messages = Message::where('relationship_id', $rel->id)->orderByDesc('id')->limit(100)->get()->reverse()->values();
        $attachments = MessageAttachment::whereIn('message_id', $messages->pluck('id'))->get()->keyBy('message_id');

        return $messages->map(fn ($m) => $m->toArray() + ['attachment' => $attachments->get($m->id)?->toArray()]);
    }

    public function send(Request $request, string $id)
    {
        $rel = Access::relationship($request->user(), $id, true);
        ChatController::assertNotBlocked($rel);
        $data = $request->validate(['body' => 'required|string|max:4000', 'client_key' => 'required|string|max:64']);

        $message = Message::firstOrCreate(
            ['sender_id' => $request->user()->id, 'client_key' => $data['client_key']],
            ['relationship_id' => $rel->id, 'body' => $data['body']],
        );
        if ($message->wasRecentlyCreated) {
            ChatController::notifyMessage($rel, $request->user());
        }

        return $message;
    }

    // ---- appointments and attendance ----

    public function appointments(Request $request)
    {
        return Appointment::with([
            'relationship.client.user:id,name,photo_path',
            'relationship.trainer:id,user_id,display_name',
            'relationship.trainer.user:id,photo_path',
        ])->whereIn('relationship_id', $this->relationshipIds($request))->orderByDesc('starts_at')->limit(100)->get()
            ->map(function ($appointment) {
                $row = $appointment->toArray();
                $row['relationship']['client']['user']['photo_url'] = $appointment->relationship->client->user->photoUrl();
                $row['relationship']['trainer']['photo_url'] = $appointment->relationship->trainer->user->photoUrl();

                return $row;
            });
    }

    public function slots(Request $request, string $id)
    {
        $rel = Access::relationship($request->user(), $id, true);

        return AvailabilityRule::where('trainer_id', $rel->trainer_id)->orderBy('weekday')->orderBy('start_time')->get();
    }

    public function book(Request $request, FeatureEvaluator $features)
    {
        $data = $request->validate([
            'relationship_id' => 'required|string', 'starts_at' => 'required|date|after:now', 'minutes' => 'required|integer|between:15,240',
            'mode' => 'required|in:in_person,online', 'note' => 'nullable|string|max:255',
        ]);
        $user = $request->user();
        $rel = Access::relationship($user, $data['relationship_id'], true);
        $start = Carbon::parse($data['starts_at'])->utc();
        $end = $start->copy()->addMinutes((int) $data['minutes']);

        if ($user->role === 'client') {
            $features->require($rel->trainer, 'schedule.client_self_booking');
            $local = $start->copy()->setTimezone($rel->trainer->timezone);
            $localEnd = $end->copy()->setTimezone($rel->trainer->timezone);
            $within = $local->isSameDay($localEnd) && AvailabilityRule::where('trainer_id', $rel->trainer_id)->where('weekday', $local->dayOfWeek)
                ->where('start_time', '<=', $local->format('H:i:s'))->where('end_time', '>=', $localEnd->format('H:i:s'))->exists();
            abort_unless($within, 422, 'That time is outside the trainer\'s availability.');
        }

        return DB::transaction(function () use ($rel, $user, $data, $start, $end) {
            $rel->trainer->newQuery()->lockForUpdate()->find($rel->trainer_id); // serialises bookings per trainer
            $clash = Appointment::where('trainer_id', $rel->trainer_id)->whereIn('status', ['requested', 'confirmed'])
                ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists();
            abort_if($clash, 409, 'That time is already taken.');
            $appointment = Appointment::create([
                'relationship_id' => $rel->id, 'trainer_id' => $rel->trainer_id, 'starts_at' => $start, 'ends_at' => $end,
                'mode' => $data['mode'], 'note' => $data['note'] ?? null, 'status' => $user->role === 'trainer' ? 'confirmed' : 'requested',
            ]);
            $at = $start->copy()->setTimezone($user->role === 'trainer' ? $rel->client->timezone : $rel->trainer->timezone)->format('D j M, g:i A');
            Access::notify($user->role === 'trainer' ? $rel->client->user_id : $rel->trainer->user_id,
                \Illuminate\Support\Str::limit($user->role === 'trainer' ? "Session booked for $at" : "{$user->name} requested a session on $at", 250),
                $user->role === 'trainer' ? '/client/calendar' : '/trainer/calendar');

            return $appointment;
        });
    }

    public function appointmentAction(Request $request, string $id)
    {
        $user = $request->user();
        $appointment = Appointment::whereIn('relationship_id', $this->relationshipIds($request))->findOrFail($id);
        $data = $request->validate(['action' => 'required|in:confirm,reject,cancel,completed,no_show', 'consume_credit' => 'boolean']);
        $allowed = $user->role === 'trainer'
            ? ['requested' => ['confirm', 'reject', 'cancel'], 'confirmed' => ['cancel', 'completed', 'no_show']]
            : ['requested' => ['cancel'], 'confirmed' => ['cancel']];
        $charged = DB::transaction(function () use (&$appointment, $data, $allowed, $user) {
            // Checked on the locked row, so a cancel and a completion cannot both go through.
            $appointment = Appointment::lockForUpdate()->findOrFail($appointment->id);
            abort_unless(in_array($data['action'], $allowed[$appointment->status] ?? []), 409, 'That change is not allowed for this appointment.');
            abort_if(in_array($data['action'], ['completed', 'no_show']) && $appointment->starts_at->isFuture(), 409, 'Attendance cannot be recorded before the session starts.');
            abort_if($user->role === 'client' && $appointment->status === 'confirmed' && $appointment->starts_at->isPast(), 409, 'This session has already started, so it can no longer be cancelled.');
            $appointment->update(['status' => ['confirm' => 'confirmed', 'reject' => 'rejected', 'cancel' => 'cancelled'][$data['action']] ?? $data['action']]);

            return ($data['consume_credit'] ?? false) && in_array($data['action'], ['completed', 'no_show']) ? Billing::consumeCredit($appointment) : null;
        });
        Access::audit($user, "appointment.{$data['action']}", $appointment);
        $rel = $appointment->relationship;
        Access::notify($user->role === 'trainer' ? $rel->client->user_id : $rel->trainer->user_id,
            $user->role === 'client' ? "{$user->name} cancelled a gym session" : "Appointment {$appointment->status}",
            $user->role === 'trainer' ? '/client/calendar' : '/trainer/calendar');

        return $appointment->unsetRelation('relationship')->toArray() + ['credit_consumed' => $charged];
    }

    // ---- payments, protected files, meal feedback ----

    public function reviewProof(Request $request, string $id)
    {
        $t = Access::trainer($request->user());
        $proof = PaymentProof::whereHas('invoice.relationship', fn ($q) => $q->where('trainer_id', $t->id))->findOrFail($id);
        $data = $request->validate([
            'decision' => 'required|in:verify,reject', 'amount_minor' => 'required_if:decision,verify|integer|min:1',
            'note' => 'required_if:decision,reject|nullable|string|max:255',
        ]);
        $client = $proof->invoice->relationship->client;
        if ($data['decision'] === 'verify') {
            $result = Billing::verifyClientPayment($proof, $data['amount_minor'], $request->user());
        } else {
            $proof = DB::transaction(function () use ($proof, $data) {
                ClientInvoice::lockForUpdate()->find($proof->invoice_id); // same lock order as verification
                $proof = PaymentProof::lockForUpdate()->findOrFail($proof->id);
                abort_unless($proof->status === 'submitted', 409, 'This proof has already been reviewed.');
                $proof->update(['status' => 'rejected', 'review_note' => $data['note']]);

                return $proof;
            });
            Access::audit($request->user(), 'payment.rejected', $proof, ['note' => $data['note']]);
            $result = $proof;
        }
        Access::notify($client->user_id, $data['decision'] === 'verify' ? 'Payment verified, receipt issued' : 'Payment proof rejected', '/client/packages');

        return $result;
    }

    public function proofFile(Request $request, string $id)
    {
        $proof = PaymentProof::with('invoice')->findOrFail($id);
        Access::relationship($request->user(), $proof->invoice->relationship_id);

        return Storage::disk('local')->response($proof->proof_path);
    }

    public function qrFile(Request $request, string $id)
    {
        $method = PaymentMethod::whereNotNull('qr_path')->findOrFail($id);
        $user = $request->user();
        $allowed = $user->role === 'trainer'
            ? $method->trainer_id === $user->trainer->id
            : Relationship::where('client_id', Access::client($user)->id)->where('trainer_id', $method->trainer_id)->where('status', 'active')->exists();
        abort_unless($allowed, 404);

        $disk = Storage::disk('local');

        return $request->boolean('download')
            ? $disk->download($method->qr_path, 'payment-qr.'.pathinfo($method->qr_path, PATHINFO_EXTENSION))
            : $disk->response($method->qr_path);
    }

    public function mealFeedback(Request $request, string $id)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate(['feedback' => 'required|string|max:1000']);
        $meal = Meal::whereIn('client_id', Relationship::where('trainer_id', $t->id)->where('status', 'active')->where('share_nutrition', true)->select('client_id'))->findOrFail($id);
        $meal->update(['trainer_feedback' => $data['feedback']]);

        return $meal;
    }
}
