<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Account\Photo;
use App\Models\Invitation;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Profile photos for every account, and the public list of trainers who chose to be shown. */
class ProfilePhotoController extends Controller
{
    public function store(Request $request)
    {
        $request->validate(['photo' => 'required|file|mimes:jpg,jpeg,png,webp|max:8192']);
        $jpeg = Photo::jpeg($request->file('photo')->getRealPath());
        $user = $request->user();
        $old = $user->photo_path;
        $path = "avatars/{$user->id}/".Str::random(24).'.jpg';
        Storage::disk('local')->put($path, $jpeg);
        $user->forceFill(['photo_path' => $path])->save();
        if ($old) {
            Storage::disk('local')->delete($old);
        }

        return ['photo_url' => $user->photoUrl()];
    }

    public function destroy(Request $request)
    {
        $user = $request->user();
        if ($user->photo_path) {
            Storage::disk('local')->delete($user->photo_path);
            $user->forceFill(['photo_path' => null])->save();
        }

        return response()->noContent();
    }

    /** Signed-in access: yourself, an administrator, or the other side of a trainer connection. */
    public function show(Request $request, User $user)
    {
        $viewer = $request->user();
        abort_unless($viewer->id === $user->id || $viewer->role === 'super_admin' || $this->connected($viewer, $user), 404);

        return $this->file($user, 'private, max-age=86400');
    }

    /** Serve a profile photo after another action has already authorised the viewer. */
    public function serve(User $user, string $cache = 'private, max-age=300')
    {
        return $this->file($user, $cache);
    }

    public function trainers()
    {
        $trainers = TrainerProfile::with('user:id,status,photo_path')->where('listed', true)->where('review_state', 'approved')->latest()->limit(60)->get();

        return Access::operationalTrainers($trainers)->values()
            ->map(fn ($t) => $this->card($t));
    }

    public function publicTrainer(TrainerProfile $trainer)
    {
        abort_unless($trainer->listed && $trainer->review_state === 'approved' && Access::operational($trainer), 404, 'This trainer profile is not public.');

        return $this->card($trainer);
    }

    /** Only what the trainer wrote for the public: never email, phone or review notes. */
    private function card(TrainerProfile $t): array
    {
        return $t->only(['id', 'display_name', 'bio', 'specialties', 'experience']) + [
            'photo_url' => $t->user->photo_path ? "/api/v1/public/trainers/{$t->id}/photo?v=".$t->user->photoVersion() : null,
        ];
    }

    public function trainerPhoto(TrainerProfile $trainer)
    {
        abort_unless($trainer->listed && Access::operational($trainer), 404);

        // Short cache, so hiding a profile takes effect quickly.
        return $this->file($trainer->user, 'public, max-age=300');
    }

    private function file(User $user, string $cache)
    {
        abort_unless($user->photo_path && Storage::disk('local')->exists($user->photo_path), 404);

        return response()->file(Storage::disk('local')->path($user->photo_path), [
            'Content-Type' => 'image/jpeg', 'Cache-Control' => $cache, 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function connected(User $viewer, User $other): bool
    {
        [$trainer, $client] = $viewer->role === 'trainer' ? [$viewer->trainer, $other->client] : [$other->trainer, $viewer->client];
        if (! $trainer || ! $client) {
            return false;
        }

        if (Relationship::where('trainer_id', $trainer->id)->where('client_id', $client->id)->whereIn('status', ['active', 'requested'])->exists()) {
            return true;
        }

        // An emailed invitation lets the trainee see the trainer before they accept.
        return $viewer->role === 'client'
            && Invitation::where('trainer_id', $trainer->id)->where('email', $viewer->email)
                ->whereNull('revoked_at')->where('expires_at', '>', now())
                ->where(fn ($q) => $q->where('reusable', true)->orWhere('uses', 0))->exists();
    }
}
