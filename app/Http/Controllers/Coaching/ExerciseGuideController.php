<?php

namespace App\Http\Controllers\Coaching;

use App\Domain\Access;
use App\Http\Controllers\Controller;
use App\Models\ClientPackage;
use App\Models\Exercise;
use App\Models\ExerciseGuide;
use App\Models\Relationship;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Trainer demonstration videos and form advice, shown to their trainees on every workout with that exercise. */
class ExerciseGuideController extends Controller
{
    private const TEXT = ['muscle', 'how_to', 'form_tips', 'mistakes', 'video_url'];

    public function index(Request $request)
    {
        return ExerciseGuide::with('exercise:id,name,muscle_group')->where('trainer_id', Access::trainer($request->user())->id)->latest('updated_at')->get();
    }

    /** The trainee's video library: every guide from trainers they currently pay. */
    public function clientIndex(Request $request)
    {
        $client = Access::client($request->user());
        $trainers = Relationship::where('client_id', $client->id)->where('status', 'active')->pluck('trainer_id');
        [$paid, $unpaid] = $trainers->partition(fn ($id) => ClientPackage::paidFor($client->id, $id));

        return [
            'locked' => ExerciseGuide::whereIn('trainer_id', $unpaid)->exists(),
            'guides' => ExerciseGuide::with('exercise:id,name,muscle_group')->whereIn('trainer_id', $paid)->latest('updated_at')->get(),
        ];
    }

    public function save(Request $request, string $exercise)
    {
        $trainer = Access::trainer($request->user());
        Exercise::where(fn ($w) => $w->whereNull('trainer_id')->orWhere('trainer_id', $trainer->id))->findOrFail($exercise);
        $data = $request->validate([
            'muscle' => 'nullable|string|max:80',
            'how_to' => 'nullable|string|max:3000',
            'form_tips' => 'nullable|string|max:3000',
            'mistakes' => 'nullable|string|max:3000',
            'video_url' => 'nullable|url:https|max:500',
            // mimes checks the file itself, and still accepts phone recordings whose type arrives blank.
            'video' => 'nullable|file|mimes:mp4,mov,m4v,webm|max:51200',
            'remove_video' => 'nullable|boolean',
            'copy_video_from' => 'nullable|string',
        ]);

        $guide = ExerciseGuide::firstOrNew(['trainer_id' => $trainer->id, 'exercise_id' => $exercise]);
        $old = $guide->video_path;
        foreach (self::TEXT as $field) {
            $guide->$field = $data[$field] ?? null;
        }
        if ($request->hasFile('video')) {
            $guide->video_path = $request->file('video')->store("guides/{$trainer->id}", 'local');
        } elseif ($request->boolean('remove_video')) {
            $guide->video_path = null;
        } elseif ($from = $data['copy_video_from'] ?? null) {
            // Copy the file so deleting the original tutorial does not remove this one.
            $source = ExerciseGuide::where('trainer_id', $trainer->id)->whereKey($from)->first();
            abort_unless($source, 404);
            abort_unless($source->video_path || $source->video_url, 422, 'Choose a saved video that you already added.');
            if ($source->id !== $guide->id) {
                if ($source->video_path) {
                    abort_unless(Storage::disk('local')->exists($source->video_path), 422, 'That saved video is missing. Upload it again.');
                    $extension = pathinfo($source->video_path, PATHINFO_EXTENSION) ?: 'mp4';
                    $dest = "guides/{$trainer->id}/".Str::uuid().'.'.$extension;
                    abort_unless(Storage::disk('local')->copy($source->video_path, $dest), 422, 'Could not reuse that saved video. Try again.');
                    $guide->video_path = $dest;
                } else {
                    $guide->video_url = $source->video_url;
                }
            }
        }
        abort_if(! $guide->video_path && ! array_filter($guide->only(self::TEXT)), 422, 'Add a video or some instructions first.');
        $guide->save();
        if ($old && $old !== $guide->video_path) {
            Storage::disk('local')->delete($old);
        }

        return $guide;
    }

    public function destroy(Request $request, string $id)
    {
        $guide = ExerciseGuide::where('trainer_id', Access::trainer($request->user())->id)->findOrFail($id);
        if ($guide->video_path) {
            Storage::disk('local')->delete($guide->video_path);
        }
        $guide->delete();

        return response()->noContent();
    }

    public function video(Request $request, string $id)
    {
        $guide = ExerciseGuide::whereNotNull('video_path')->findOrFail($id);
        $user = $request->user();
        if ($user->role === 'trainer') {
            abort_unless($guide->trainer_id === Access::trainer($user)->id, 404);
        } else {
            abort_unless(ClientPackage::paidFor(Access::client($user)->id, $guide->trainer_id), 404);
        }
        abort_unless(Storage::disk('local')->exists($guide->video_path), 404);

        // A file response supports byte ranges, which phones need to play video.
        return response()->file(Storage::disk('local')->path($guide->video_path), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
