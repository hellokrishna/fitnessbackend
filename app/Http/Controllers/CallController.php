<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Account\Notifier;
use App\Domain\Entitlements\FeatureEvaluator;
use App\Models\CallSession;
use App\Models\ChatBlock;
use App\Models\Notice;
use App\Models\Relationship;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Voice and video calls between a trainer and a client. The server only passes the WebRTC offer and answer
 * between the two browsers; the audio and video go directly from one device to the other.
 */
class CallController extends Controller
{
    private const RING_SECONDS = 45;

    private const SILENT_SECONDS = 60;

    public function config()
    {
        $calls = config('providers.calls');
        $servers = [['urls' => $calls['stun_url']]];
        if ($calls['turn_url']) {
            $servers[] = ['urls' => $calls['turn_url'], 'username' => $calls['turn_username'], 'credential' => $calls['turn_credential']];
        }

        return ['ice_servers' => $servers];
    }

    public function start(Request $request, string $id, FeatureEvaluator $features)
    {
        $user = $request->user();
        $rel = Access::relationship($user, $id, true);
        ChatController::assertNotBlocked($rel);
        $data = $request->validate(['mode' => 'required|in:voice,video', 'offer' => 'required|string|max:100000']);
        $features->require($rel->trainer, "communication.{$data['mode']}_calls");

        $call = DB::transaction(function () use ($rel, $user, $data) {
            // Locking the connection stops both people from starting a call at the same moment.
            Relationship::whereKey($rel->id)->lockForUpdate()->first();
            foreach (CallSession::where('relationship_id', $rel->id)->whereIn('status', ['ringing', 'active'])->get() as $open) {
                $this->expire($open);
                // Calling again replaces your own unanswered or dropped attempt.
                if ($open->status === 'ringing' && $open->caller_id === $user->id) {
                    $this->finish($open, 'cancelled');
                }
                abort_if(in_array($open->status, ['ringing', 'active'], true), 409, 'There is already a call on this connection. Answer it or try again in a moment.');
            }

            return CallSession::create([
                'relationship_id' => $rel->id, 'caller_id' => $user->id, 'mode' => $data['mode'], 'offer' => $data['offer'],
                'status' => 'ringing', 'caller_seen_at' => now(),
            ]);
        });

        Access::audit($user, "call.{$data['mode']}_started", $rel);
        $recipient = ChatController::otherUserId($rel, $user);
        $link = $this->messagesLink($user);
        // Kept in the notification list only. Email or an ordinary alert would be too slow, so the phone is rung instead.
        Notice::create(['user_id' => $recipient, 'title' => Str::limit($user->name, 60)." is calling you ({$data['mode']})", 'link' => $link]);
        app()->terminating(fn () => app(Notifier::class)->ring($recipient, $call->id, $data['mode'], $link));

        return response()->json(['id' => $call->id, 'status' => $call->status], 201);
    }

    /** The call ringing for me right now, if any. */
    public function incoming(Request $request, FeatureEvaluator $features)
    {
        $user = $request->user();
        if ($user->role === 'trainer' && ! ($user->trainer && Access::operational($user->trainer))) {
            return ['call' => null];
        }
        $mine = $user->role === 'trainer'
            ? Relationship::where('trainer_id', $user->trainer->id)
            : Relationship::where('client_id', Access::client($user)->id);
        $calls = CallSession::whereIn('relationship_id', $mine->where('status', 'active')->select('id'))
            ->where('status', 'ringing')->where('caller_id', '!=', $user->id)->latest()->get();

        foreach ($calls as $call) {
            $this->expire($call);
            $rel = $call->relationship;
            if ($call->status !== 'ringing' || ChatBlock::where('relationship_id', $rel->id)->exists()
                || ! $features->decide($rel->trainer, "communication.{$call->mode}_calls")['enabled']) {
                continue;
            }

            return ['call' => [
                'id' => $call->id, 'mode' => $call->mode, 'offer' => $call->offer,
                'name' => User::whereKey($call->caller_id)->value('name'),
            ]];
        }

        return ['call' => null];
    }

    public function answer(Request $request, string $id)
    {
        $data = $request->validate(['answer' => 'required|string|max:100000']);
        [$call, $rel] = $this->mine($request->user(), $id);
        ChatController::assertNotBlocked($rel);
        abort_if($call->caller_id === $request->user()->id, 403, 'You cannot answer your own call.');
        $this->expire($call);
        $answered = CallSession::whereKey($call->id)->where('status', 'ringing')->update([
            'status' => 'active', 'answer' => $data['answer'], 'answered_at' => now(), 'callee_seen_at' => now(),
        ]);
        abort_unless($answered, 409, 'This call is no longer ringing.');

        return ['status' => 'active'];
    }

    /** Polled by both sides while the call is open. */
    public function show(Request $request, string $id)
    {
        [$call, $rel] = $this->mine($request->user(), $id);
        $caller = $call->caller_id === $request->user()->id;
        if (ChatBlock::where('relationship_id', $rel->id)->exists()) {
            $this->finish($call, 'ended');
        }
        $this->expire($call);
        if (in_array($call->status, ['ringing', 'active'], true)) {
            $call->update([$caller ? 'caller_seen_at' : 'callee_seen_at' => now()]);
        }

        return ['status' => $call->status, 'answer' => $caller ? $call->answer : null];
    }

    public function end(Request $request, string $id)
    {
        [$call] = $this->mine($request->user(), $id);
        $this->expire($call);
        if ($call->status === 'active') {
            $this->finish($call, 'ended');
        } elseif ($call->status === 'ringing') {
            $caller = $call->caller_id === $request->user()->id;
            if ($this->finish($call, $caller ? 'cancelled' : 'declined') && $caller) {
                $this->missed($call);
            }
        }

        return ['status' => $call->status];
    }

    /** @return array{0: CallSession, 1: Relationship} A call on one of my own connections, else 404. */
    private function mine(User $user, string $id): array
    {
        $call = CallSession::findOrFail($id);

        return [$call, Access::relationship($user, $call->relationship_id, true)];
    }

    private function expire(CallSession $call): void
    {
        if ($call->status === 'ringing' && $call->created_at->lt(now()->subSeconds(self::RING_SECONDS))) {
            // Both sides poll, so only the request that closed the call sends the notice.
            if ($this->finish($call, 'missed')) {
                $this->missed($call);
            }
        } elseif ($call->status === 'active') {
            $cutoff = now()->subSeconds(self::SILENT_SECONDS);
            if ($call->caller_seen_at?->lt($cutoff) || $call->callee_seen_at?->lt($cutoff)) {
                $this->finish($call, 'ended');
            }
        }
    }

    /** Closes an open call once; later requests leave the first outcome in place. */
    private function finish(CallSession $call, string $status): bool
    {
        $closed = CallSession::whereKey($call->id)->whereIn('status', ['ringing', 'active'])
            ->update(['status' => $status, 'ended_at' => now(), 'offer' => null, 'answer' => null]);
        $call->refresh();

        return $closed > 0;
    }

    private function missed(CallSession $call): void
    {
        $caller = User::find($call->caller_id);
        $recipient = ChatController::otherUserId($call->relationship, $caller);
        Access::notify($recipient, "Missed {$call->mode} call from ".Str::limit($caller->name, 60), $this->messagesLink($caller));
    }

    private function messagesLink(User $sender): string
    {
        return $sender->role === 'trainer' ? '/client/messages' : '/trainer/messages';
    }
}
