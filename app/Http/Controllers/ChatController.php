<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Account\Notifier;
use App\Domain\Account\UploadGuard;
use App\Domain\Entitlements\FeatureEvaluator;
use App\Models\AbuseReport;
use App\Models\ChatBlock;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\Notice;
use App\Models\Relationship;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Attachments, voice notes, blocking, reporting, call links and email inside a trainer-client conversation. */
class ChatController extends Controller
{
    private const IMAGES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    private const FILES = ['application/pdf', 'text/plain', 'text/csv', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

    // Content sniffing reports MediaRecorder audio containers as video/webm or video/mp4.
    private const VOICE = ['audio/webm', 'video/webm', 'audio/ogg', 'application/ogg', 'audio/mp4', 'video/mp4', 'audio/x-m4a', 'audio/mpeg', 'audio/wav', 'audio/x-wav'];

    public static function assertNotBlocked(Relationship $rel): void
    {
        abort_if(ChatBlock::where('relationship_id', $rel->id)->exists(), 403, 'Messaging is blocked for this connection.');
    }

    public static function otherUserId(Relationship $rel, User $user): int
    {
        return $user->role === 'trainer' ? $rel->client->user_id : $rel->trainer->user_id;
    }

    /** One unread notice per conversation is enough. */
    public static function notifyMessage(Relationship $rel, User $sender): void
    {
        $recipient = self::otherUserId($rel, $sender);
        $title = 'New message from '.Str::limit($sender->name, 60);
        $link = $sender->role === 'trainer' ? '/client/messages' : '/trainer/messages';
        if (! Notice::where(['user_id' => $recipient, 'title' => $title, 'link' => $link])->whereNull('read_at')->exists()) {
            Access::notify($recipient, $title, $link);
        }
    }

    public function attach(Request $request, string $id, FeatureEvaluator $features)
    {
        $user = $request->user();
        $rel = Access::relationship($user, $id, true);
        self::assertNotBlocked($rel);
        $data = $request->validate([
            'file' => 'required|file|max:'.config('uploads.attachment_max_kb'), 'client_key' => 'required|string|max:64',
            'body' => 'nullable|string|max:4000', 'voice' => 'boolean', 'duration_seconds' => 'nullable|integer|between:0,600',
        ]);
        // A retried upload returns the message already stored.
        if ($existing = Message::where(['sender_id' => $user->id, 'client_key' => $data['client_key']])->first()) {
            abort_unless($existing->relationship_id === $rel->id, 409, 'This upload was already used elsewhere.');

            return $this->present($existing);
        }

        $file = $request->file('file');
        $mime = (string) $file->getMimeType();
        if ($request->boolean('voice')) {
            $features->require($rel->trainer, 'communication.voice_messages');
            in_array($mime, self::VOICE, true) || UploadGuard::reject('That recording format is not supported.');
            $kind = 'voice';
        } elseif (in_array($mime, self::IMAGES, true)) {
            getimagesize($file->getRealPath()) || UploadGuard::reject('That image could not be read.');
            $kind = 'image';
        } else {
            in_array($mime, self::FILES, true) || UploadGuard::reject('Send an image, PDF, text or Office document.');
            $kind = 'file';
        }

        $path = $file->store("chat/{$rel->id}", 'local');
        $name = Str::limit(preg_replace('/[^\pL\pN ._\-()]/u', '_', $file->getClientOriginalName()), 150, '');
        try {
            $message = DB::transaction(function () use ($rel, $user, $data, $kind, $path, $name, $mime, $file) {
                $message = Message::create([
                    'relationship_id' => $rel->id, 'sender_id' => $user->id, 'client_key' => $data['client_key'],
                    'body' => $data['body'] ?? '',
                ]);
                MessageAttachment::create([
                    'message_id' => $message->id, 'kind' => $kind, 'path' => $path, 'original_name' => $kind === 'voice' ? 'Voice message' : $name,
                    'mime' => $mime, 'size' => $file->getSize(), 'duration_seconds' => $data['duration_seconds'] ?? null,
                ]);

                return $message;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
        self::notifyMessage($rel, $user);

        return response()->json($this->present($message), 201);
    }

    private function present(Message $message): array
    {
        return $message->toArray() + ['attachment' => MessageAttachment::where('message_id', $message->id)->first()?->toArray()];
    }

    public function file(Request $request, string $id)
    {
        $attachment = MessageAttachment::findOrFail($id);
        // Tenancy check on every download: the user must still belong to the conversation.
        Access::relationship($request->user(), Message::findOrFail($attachment->message_id)->relationship_id);
        abort_unless(Storage::disk('local')->exists($attachment->path), 404);
        $mime = $attachment->kind === 'voice' ? str_replace('video/', 'audio/', $attachment->mime) : $attachment->mime;

        return Storage::disk('local')->response($attachment->path, $attachment->original_name, [
            'Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ], in_array($attachment->kind, ['image', 'voice']) ? 'inline' : 'attachment');
    }

    public function block(Request $request, string $id)
    {
        $rel = Access::relationship($request->user(), $id);
        ChatBlock::firstOrCreate(['relationship_id' => $rel->id, 'blocker_id' => $request->user()->id]);
        Access::audit($request->user(), 'chat.blocked', $rel);

        return response()->noContent();
    }

    public function unblock(Request $request, string $id)
    {
        $rel = Access::relationship($request->user(), $id);
        ChatBlock::where(['relationship_id' => $rel->id, 'blocker_id' => $request->user()->id])->delete();
        Access::audit($request->user(), 'chat.unblocked', $rel);

        return response()->noContent();
    }

    public function report(Request $request, string $id)
    {
        $user = $request->user();
        $rel = Access::relationship($user, $id);
        $data = $request->validate([
            'reason' => 'required|in:harassment,inappropriate,spam,safety,other', 'details' => 'nullable|string|max:1000',
            'message_id' => 'nullable|string',
        ]);
        if ($data['message_id'] ?? null) {
            abort_unless(Message::where('relationship_id', $rel->id)->whereKey($data['message_id'])->exists(), 404);
        }
        $report = AbuseReport::create($data + ['relationship_id' => $rel->id, 'reporter_id' => $user->id]);
        Access::audit($user, 'chat.reported', $report);
        foreach (User::where('role', 'super_admin')->pluck('id') as $admin) {
            Access::notify($admin, 'A conversation was reported', '/admin/settings');
        }

        return response()->json(['id' => $report->id], 201);
    }

    /** A private room per relationship at the configured meeting provider. */
    public function call(Request $request, string $id, FeatureEvaluator $features)
    {
        $user = $request->user();
        $rel = Access::relationship($user, $id, true);
        self::assertNotBlocked($rel);
        $mode = $request->validate(['mode' => 'required|in:voice,video'])['mode'];
        $features->require($rel->trainer, "communication.{$mode}_calls");
        // Derived from the app key, so it cannot be guessed from the relationship ID.
        $room = 'nexis-'.substr(hash_hmac('sha256', "meeting|{$rel->id}", (string) config('app.key')), 0, 40);
        $url = rtrim((string) config('providers.meetings.base_url'), '/')."/$room".($mode === 'voice' ? '#config.startWithVideoMuted=true' : '');
        Access::audit($user, "call.{$mode}_link_opened", $rel);
        $title = Str::limit($user->name, 60)." started a $mode call";
        $link = $user->role === 'trainer' ? '/client/messages' : '/trainer/messages';
        $recipient = self::otherUserId($rel, $user);
        if (! Notice::where(['user_id' => $recipient, 'title' => $title])->where('created_at', '>', now()->subMinutes(5))->exists()) {
            Access::notify($recipient, $title, $link);
        }

        return ['url' => $url];
    }

    public function email(Request $request, string $id, FeatureEvaluator $features)
    {
        $trainer = Access::trainer($request->user());
        $rel = Access::relationship($request->user(), $id, true);
        self::assertNotBlocked($rel);
        $features->require($trainer, 'communication.email');
        abort_unless(Notifier::mailConfigured(), 503, 'No email provider is configured, so email cannot be sent.');
        $data = $request->validate(['subject' => 'required|string|max:150', 'message' => 'required|string|max:5000']);
        $client = $rel->client->user;
        try {
            Mail::raw("{$data['message']}\n\nSent by {$trainer->display_name} through Nexis Trainer.",
                fn ($m) => $m->to($client->email)->replyTo($request->user()->email, $trainer->display_name)->subject($data['subject']));
        } catch (\Throwable $e) {
            report($e);
            abort(503, 'The email provider did not accept the message. Try again later.');
        }
        Access::audit($request->user(), 'chat.email_sent', $rel, ['subject' => $data['subject']]);

        return ['message' => 'Email handed to the mail provider.'];
    }
}
