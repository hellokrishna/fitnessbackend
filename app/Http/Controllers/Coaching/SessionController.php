<?php

namespace App\Http\Controllers\Coaching;

use App\Domain\Access;
use App\Domain\Coaching;
use App\Domain\CoachingScope;
use App\Domain\WorkoutTiming;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\Controller;
use App\Models\Goal;
use App\Models\Meal;
use App\Models\MealPhoto;
use App\Models\Measurement;
use App\Models\Workout;
use App\Models\WorkoutPost;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Workout session timing, the chat and videos on a workout, and the trainer's full client log. */
class SessionController extends Controller
{
    /** A workout the signed-in user belongs to, else 404. Trainers need an active connection. */
    private function workout(Request $request, string $id): array
    {
        $workout = Workout::findOrFail($id);
        abort_unless($workout->relationship_id, 404);
        $rel = Access::relationship($request->user(), $workout->relationship_id);

        return [$workout, $rel];
    }

    public function start(Request $request, string $id)
    {
        $client = Access::client($request->user());

        return DB::transaction(function () use ($request, $client, $id) {
            $workout = Workout::where('client_id', $client->id)->lockForUpdate()->findOrFail($id);
            if ($workout->relationship_id) {
                Access::relationship($request->user(), $workout->relationship_id, true);
            }
            if (! $workout->started_at) {
                abort_if(in_array($workout->status, Coaching::DONE) || ! Coaching::isAvailable($workout, $client->timezone), 409, 'This workout is not open.');
                $workout->update(['started_at' => now(), 'status' => 'in_progress']);
            }

            return $workout;
        });
    }

    public function timer(Request $request, string $id)
    {
        $client = Access::client($request->user());
        $action = $request->validate(['action' => 'required|in:pause,resume,end_rest'])['action'];

        return DB::transaction(function () use ($request, $client, $id, $action) {
            $workout = Workout::where('client_id', $client->id)->lockForUpdate()->findOrFail($id);
            if ($workout->relationship_id) {
                Access::relationship($request->user(), $workout->relationship_id, true);
            }
            abort_unless($workout->status === 'in_progress' && $workout->started_at, 409, 'Start the workout first.');
            match ($action) {
                'pause' => WorkoutTiming::pause($workout),
                'resume' => WorkoutTiming::resume($workout),
                'end_rest' => WorkoutTiming::endRest($workout),
            };
            $workout->save();

            return $workout;
        });
    }

    /** A trainer records sets during a session they are coaching. */
    public function trainerLogSet(Request $request, string $id, int $exercise, int $set)
    {
        [$workout, $rel] = $this->workout($request, $id);

        return app(ClientController::class)->recordSet($request, $workout, $rel, $exercise, $set);
    }

    public function trainerFinish(Request $request, string $id)
    {
        [$workout, $rel] = $this->workout($request, $id);

        return app(ClientController::class)->closeWorkout($request, $workout, $rel);
    }

    private function present(WorkoutPost $post): array
    {
        return $post->only(['id', 'exercise_index', 'sender_id', 'body', 'media_kind', 'created_at'])
            + ['sender_name' => $post->sender->name, 'sender_role' => $post->sender->role];
    }

    public function index(Request $request, string $id)
    {
        [$workout] = $this->workout($request, $id);

        return WorkoutPost::with('sender:id,name,role')->where('workout_id', $workout->id)->oldest()->orderBy('id')->get()
            ->map(fn ($p) => $this->present($p));
    }

    public function store(Request $request, string $id)
    {
        [$workout, $rel] = $this->workout($request, $id);
        abort_unless($rel->status === 'active', 409, 'This trainer connection is not active.');
        ChatController::assertNotBlocked($rel);
        $data = $request->validate([
            'body' => 'required_without:media|nullable|string|max:2000',
            'exercise_index' => 'nullable|integer|between:0,'.max(count($workout->exercises) - 1, 0),
            'media' => 'nullable|file|mimetypes:image/jpeg,image/png,image/webp,video/mp4,video/quicktime,video/webm|max:51200',
        ]);
        $file = $request->file('media');
        $user = $request->user();
        $post = WorkoutPost::create([
            'workout_id' => $workout->id, 'sender_id' => $user->id, 'body' => $data['body'] ?? null,
            'exercise_index' => $data['exercise_index'] ?? null,
            'path' => $file?->store("workouts/{$workout->id}", 'local'),
            'media_kind' => $file ? (str_starts_with($file->getMimeType(), 'video/') ? 'video' : 'image') : null,
        ]);
        $link = $user->role === 'trainer' ? "/client/workouts/{$workout->id}" : "/trainer/clients/{$rel->id}/log";
        Access::notify(ChatController::otherUserId($rel, $user), "{$user->name} posted on {$workout->title}", $link);

        return response()->json($this->present($post->load('sender:id,name,role')), 201);
    }

    public function file(Request $request, string $id)
    {
        $post = WorkoutPost::whereNotNull('path')->findOrFail($id);
        $this->workout($request, $post->workout_id);
        abort_unless(Storage::disk('local')->exists($post->path), 404);

        // A file response supports byte ranges, which phones need to play video.
        return response()->file(Storage::disk('local')->path($post->path), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function destroy(Request $request, string $id)
    {
        $post = WorkoutPost::where('sender_id', $request->user()->id)->findOrFail($id);
        $this->workout($request, $post->workout_id);
        if ($post->path) {
            Storage::disk('local')->delete($post->path);
        }
        $post->delete();

        return response()->noContent();
    }

    /** Everything a trainer may see about one client, newest first, respecting the client's sharing choices. */
    public function clientLog(Request $request, string $id)
    {
        $rel = CoachingScope::trainerClient($request->user(), $id);
        $photos = $rel->share_nutrition && CoachingScope::enabled($rel->trainer, 'nutrition.photo_logging');

        return [
            'name' => $rel->client->user->name,
            'workouts' => Workout::with('logs')->where('relationship_id', $rel->id)->where('status', '!=', 'cancelled')
                ->whereDate('scheduled_date', '<=', now($rel->client->timezone)->toDateString())->orderByDesc('scheduled_date')->limit(60)->get()
                ->map(fn ($w) => $w->toArray() + ['available' => Coaching::isAvailable($w, $rel->client->timezone)]),
            'measurements' => $rel->share_progress ? Measurement::where('client_id', $rel->client_id)->orderByDesc('measured_on')->limit(500)->get() : null,
            'goals' => $rel->share_progress ? Goal::where('client_id', $rel->client_id)->latest()->get() : null,
            'meals' => $rel->share_nutrition ? Meal::where('client_id', $rel->client_id)->orderByDesc('eaten_on')->latest()->limit(90)->get() : null,
            'meal_photos' => $photos ? MealPhoto::where('client_id', $rel->client_id)->whereNotNull('meal_id')->latest()->limit(200)->get() : [],
        ];
    }
}
