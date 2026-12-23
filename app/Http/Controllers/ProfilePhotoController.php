<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Profile photos for every account, and the public list of trainers who chose to be shown. */
class ProfilePhotoController extends Controller
{
    private const MAX_SIDE = 1200;

    public function store(Request $request)
    {
        $request->validate(['photo' => 'required|file|mimes:jpg,jpeg,png,webp|max:8192']);
        $jpeg = $this->reencode($request->file('photo')->getRealPath());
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

    public function trainers()
    {
        return TrainerProfile::with('user')->where('listed', true)->where('review_state', 'approved')->latest()->limit(60)->get()
            ->filter(fn ($t) => Access::operational($t))->values()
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

        return Relationship::where('trainer_id', $trainer->id)->where('client_id', $client->id)->whereIn('status', ['active', 'requested'])->exists();
    }

    /** Re-encoding drops location and camera metadata along with anything hidden in the file. */
    private function reencode(string $path): string
    {
        [$width, $height] = @getimagesize($path) ?: [0, 0];
        abort_unless($width > 0 && $height > 0 && $width * $height <= 40_000_000, 422, 'That photo could not be read or is too large.');
        $image = @imagecreatefromstring(file_get_contents($path));
        abort_unless($image, 422, 'That photo could not be read.');
        // Phone cameras store rotation as a tag, which is lost on re-encoding.
        $turn = function_exists('exif_read_data') ? [3 => 180, 6 => -90, 8 => 90][@exif_read_data($path)['Orientation'] ?? 0] ?? 0 : 0;
        if ($turn) {
            $image = imagerotate($image, $turn, 0);
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $canvas = imagecreatetruecolor((int) round($width * $scale), (int) round($height * $scale));
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, imagesx($canvas), imagesy($canvas), $width, $height);
        ob_start();
        imagejpeg($canvas, null, 85);

        return ob_get_clean();
    }
}
