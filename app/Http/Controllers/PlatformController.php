<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Account\Legal;
use App\Domain\Refunds;
use App\Models\AbuseReport;
use App\Models\AccountSecurity;
use App\Models\ClosureRequest;
use App\Models\NoticeDelivery;
use App\Models\PushSubscription;
use App\Models\Relationship;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Platform settings and legal texts, plus the Super Admin queues for closures, reports and failed deliveries. */
class PlatformController extends Controller
{
    public function publicSettings()
    {
        return ['support_email' => Legal::setting('support_email'), 'support_phone' => Legal::setting('support_phone')];
    }

    public function legal(string $doc)
    {
        return Legal::document($doc);
    }

    public function settings()
    {
        return $this->publicSettings() + ['documents' => [Legal::document('terms'), Legal::document('privacy')]];
    }

    public function saveContact(Request $request)
    {
        $data = $request->validate(['support_email' => 'nullable|email|max:190', 'support_phone' => 'nullable|string|max:40']);
        Legal::put('support_email', $data['support_email'] ?? null);
        Legal::put('support_phone', $data['support_phone'] ?? null);
        Access::audit($request->user(), 'platform.contact_updated', null, $data);

        return $this->publicSettings();
    }

    public function saveLegal(Request $request, string $doc)
    {
        $current = Legal::document($doc);
        $data = $request->validate(['body' => 'required|string|max:60000', 'version' => 'required|string|max:40', 'reviewed' => 'boolean']);
        $body = str_replace("\r\n", "\n", $data['body']);
        abort_if($body !== $current['body'] && $data['version'] === $current['version'], 422,
            'The text changed, so give it a new version label.');
        DB::transaction(function () use ($doc, $body, $data) {
            Legal::put("{$doc}_body", $body);
            Legal::put("{$doc}_version", $data['version']);
            Legal::put("{$doc}_reviewed", ($data['reviewed'] ?? false) ? '1' : '0');
        });
        Access::audit($request->user(), 'platform.legal_updated', null, [
            'doc' => $doc, 'before' => $current['version'], 'after' => $data['version'], 'sha256' => hash('sha256', $body),
            'reviewed' => (bool) ($data['reviewed'] ?? false),
        ]);

        return Legal::document($doc);
    }

    // ---- account closure ----

    public function closures()
    {
        $requests = ClosureRequest::orderByRaw("status = 'pending' desc")->orderByDesc('id')->limit(100)->get();
        $users = User::whereIn('id', $requests->pluck('user_id'))->get()->keyBy('id');

        return $requests->map(fn ($r) => $r->toArray() + ['user' => $users[$r->user_id]?->only(['id', 'name', 'email', 'role'])]);
    }

    public function decideClosure(Request $request, string $id)
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'note' => 'required_if:decision,reject|nullable|string|max:255']);

        return DB::transaction(function () use ($request, $id, $data) {
            $closure = ClosureRequest::lockForUpdate()->findOrFail($id);
            abort_unless($closure->status === 'pending', 409, 'This request has already been handled.');
            $user = User::findOrFail($closure->user_id);
            abort_if($user->role === 'super_admin', 403, 'Administrator accounts cannot be closed.');
            $closure->update([
                'status' => $data['decision'] === 'approve' ? 'approved' : 'rejected', 'admin_note' => $data['note'] ?? null,
                'handled_by' => $request->user()->id, 'handled_at' => now(),
            ]);
            Access::audit($request->user(), "account.closure_{$closure->status}", $closure, ['user_id' => $user->id]);
            if ($data['decision'] === 'approve') {
                $this->close($user);
            } else {
                Access::notify($user->id, 'Your account closure request was not completed', null, essential: true);
            }

            return $closure;
        });
    }

    /** Ends access and removes direct identifiers. Coaching, financial and audit records stay under retention rules. */
    private function close(User $user): void
    {
        $column = $user->role === 'trainer' ? 'trainer_id' : 'client_id';
        $profile = $user->role === 'trainer' ? $user->trainer : $user->client;
        $active = Relationship::where($column, $profile->id)->whereIn('status', ['active', 'requested']);
        $relationshipIds = (clone $active)->pluck('id');
        DB::table('appointments')->whereIn('relationship_id', $relationshipIds)->whereIn('status', ['requested', 'confirmed'])
            ->where('starts_at', '>', now())->update(['status' => 'cancelled', 'updated_at' => now()]);
        DB::table('workouts')->whereIn('relationship_id', $relationshipIds)->whereIn('status', ['scheduled', 'in_progress'])
            ->update(['status' => 'cancelled', 'updated_at' => now()]);
        foreach ($active->with(['trainer', 'client'])->get() as $rel) {
            Refunds::voidUnpaid($rel, 'The account was closed before payment.', $user);
            Access::notify($user->role === 'trainer' ? $rel->client->user_id : $rel->trainer->user_id,
                'A connection ended because an account was closed');
            $rel->update(['status' => 'ended', 'ended_at' => now()]);
        }
        if ($user->role === 'trainer') {
            DB::table('invitations')->where('trainer_id', $profile->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $profile->update(['display_name' => 'Closed account', 'bio' => null, 'specialties' => null, 'experience' => null, 'listed' => false]);
        } else {
            $profile->forceFill(['date_of_birth' => null, 'gender' => null])->save();
        }
        if ($user->photo_path) {
            Storage::disk('local')->delete($user->photo_path);
        }
        DB::table('sessions')->where('user_id', $user->id)->delete();
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        PushSubscription::where('user_id', $user->id)->delete();
        $user->passkeys()->delete();
        NoticeDelivery::where('user_id', $user->id)->where('status', 'pending')->update(['status' => 'skipped']);
        AccountSecurity::where('user_id', $user->id)->delete();
        $user->forceFill([
            'name' => 'Closed account', 'email' => "closed-{$user->id}@closed.invalid", 'phone' => null,
            'password' => Str::random(48), 'remember_token' => null, 'photo_path' => null, 'status' => 'closed', 'email_verified_at' => null,
        ])->save();
    }

    // ---- abuse reports ----

    public function reports()
    {
        $reports = AbuseReport::orderByRaw("status = 'open' desc")->orderByDesc('id')->limit(100)->get();
        $users = User::whereIn('id', $reports->pluck('reporter_id'))->pluck('name', 'id');
        $relationships = Relationship::with(['client.user:id,name', 'trainer:id,display_name'])
            ->whereIn('id', $reports->pluck('relationship_id'))->get()->keyBy('id');
        // Only the specifically reported message is shown, never the rest of the conversation.
        $messages = DB::table('messages')->whereIn('id', $reports->pluck('message_id')->filter())->pluck('body', 'id');

        return $reports->map(fn ($r) => $r->toArray() + [
            'reporter' => $users[$r->reporter_id] ?? 'Unknown',
            'trainer' => $relationships[$r->relationship_id]?->trainer->display_name,
            'client' => $relationships[$r->relationship_id]?->client->user->name,
            'message' => $r->message_id ? ($messages[$r->message_id] ?? null) : null,
        ]);
    }

    public function resolveReport(Request $request, string $id)
    {
        $data = $request->validate(['resolution' => 'required|string|max:255']);
        $report = AbuseReport::where('status', 'open')->findOrFail($id);
        $report->update(['status' => 'resolved', 'resolution' => $data['resolution'], 'handled_by' => $request->user()->id]);
        Access::audit($request->user(), 'chat.report_resolved', $report);
        Access::notify($report->reporter_id, 'Your report was reviewed');

        return $report;
    }

    // ---- notification failures ----

    public function failures()
    {
        $rows = NoticeDelivery::where('status', 'failed')->latest('updated_at')->limit(100)->get();
        $users = User::whereIn('id', $rows->pluck('user_id'))->pluck('email', 'id');

        return $rows->map(fn ($d) => $d->only(['id', 'channel', 'attempts', 'last_error', 'updated_at']) + ['email' => $users[$d->user_id] ?? null]);
    }

    public function retryDelivery(Request $request, string $id)
    {
        NoticeDelivery::where('status', 'failed')->findOrFail($id)->update(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => null]);
        Access::audit($request->user(), 'notification.retry', null, ['delivery' => $id]);

        return response()->noContent();
    }
}
