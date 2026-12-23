<?php

namespace App\Http\Controllers\Coaching;

use App\Domain\Access;
use App\Domain\CoachingScope;
use App\Http\Controllers\Controller;
use App\Models\ClientProfile;
use App\Models\Meal;
use App\Models\MealPhoto;
use App\Models\ProgressPhoto;
use App\Models\Relationship;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Progress photos and meal photos. Files live on the private disk and are streamed only after authorisation. */
class PhotoController extends Controller
{
    private const PROGRESS = 'progress.photo_tracking';

    private const MEAL = 'nutrition.photo_logging';

    private const IMAGE = 'required|file|image|mimes:jpg,jpeg,png,webp|max:8192';

    // ---- progress photos ----

    private function present(ProgressPhoto $photo, ?Relationship $rel): array
    {
        return $photo->toArray() + ['shared' => (bool) ($rel && $photo->shared_relationship_id === $rel->id && $photo->shared_at?->gte($rel->started_at))];
    }

    private function own(Request $request, string $id): ProgressPhoto
    {
        return ProgressPhoto::where('client_id', Access::client($request->user())->id)->findOrFail($id);
    }

    public function index(Request $request)
    {
        $client = Access::client($request->user());
        $rel = CoachingScope::activeRelationship($request->user());

        // Listing, revoking and deleting stay available even if the feature is later switched off.
        return [
            // Private photos need no trainer; only sharing depends on the connection and its features.
            'can_share' => (bool) ($rel && CoachingScope::enabled($rel->trainer, self::PROGRESS)),
            'trainer_name' => $rel?->trainer->display_name,
            'progress_shared' => (bool) $rel?->share_progress,
            'photos' => ProgressPhoto::where('client_id', $client->id)->orderByDesc('taken_on')->orderByDesc('id')->get()
                ->map(fn ($p) => $this->present($p, $rel)),
        ];
    }

    public function store(Request $request)
    {
        $client = Access::client($request->user());
        $data = $request->validate([
            'photo' => self::IMAGE, 'angle' => 'required|in:front,side,back,other',
            'taken_on' => 'required|date|before_or_equal:tomorrow', 'caption' => 'nullable|string|max:200', 'share' => 'boolean',
        ]);
        $share = (bool) ($data['share'] ?? false); // private unless the client opts in
        $rel = $share ? CoachingScope::clientFeature($request->user(), self::PROGRESS) : CoachingScope::activeRelationship($request->user());
        unset($data['photo'], $data['share']);
        $path = $request->file('photo')->store("progress/{$client->id}", 'local');
        // A day holds one photo: a new one for the same date replaces it. The lock stops two uploads both being kept.
        [$photo, $replaced] = DB::transaction(function () use ($client, $data, $path, $share, $rel) {
            ClientProfile::whereKey($client->id)->lockForUpdate()->first();
            $old = ProgressPhoto::where('client_id', $client->id)->whereDate('taken_on', $data['taken_on'])->get();
            $old->each->delete();

            return [ProgressPhoto::create($data + [
                'client_id' => $client->id, 'path' => $path,
                'shared_relationship_id' => $share ? $rel->id : null, 'shared_at' => $share ? now() : null,
            ]), $old];
        });
        $replaced->each(fn ($p) => Storage::disk('local')->delete($p->path));
        if ($share) {
            \App\Domain\Activity::tell($rel, 'photo', 'shared a progress photo', 'Progress');
        }
        Access::audit($request->user(), 'progress_photo.added', $photo, ['shared' => $share, 'replaced' => $replaced->count()]);

        return response()->json($this->present($photo, $rel), 201);
    }

    public function share(Request $request, string $id)
    {
        $photo = $this->own($request, $id);
        $share = $request->validate(['share' => 'required|boolean'])['share'];
        $rel = $share ? CoachingScope::clientFeature($request->user(), self::PROGRESS) : CoachingScope::activeRelationship($request->user());
        $photo->update(['shared_relationship_id' => $share ? $rel->id : null, 'shared_at' => $share ? now() : null]);
        Access::audit($request->user(), $share ? 'progress_photo.shared' : 'progress_photo.revoked', $photo);

        return $this->present($photo, $rel);
    }

    public function revokeAll(Request $request)
    {
        $count = ProgressPhoto::where('client_id', Access::client($request->user())->id)->whereNotNull('shared_relationship_id')
            ->update(['shared_relationship_id' => null, 'shared_at' => null]);
        Access::audit($request->user(), 'progress_photo.revoked_all', null, ['count' => $count]);

        return ['revoked' => $count];
    }

    public function destroy(Request $request, string $id)
    {
        $photo = $this->own($request, $id);
        Storage::disk('local')->delete($photo->path);
        $photo->delete();
        Access::audit($request->user(), 'progress_photo.deleted', $photo);

        return response()->noContent();
    }

    private function sharedWith(Relationship $rel)
    {
        return ProgressPhoto::where('client_id', $rel->client_id)->where('shared_relationship_id', $rel->id)->where('shared_at', '>=', $rel->started_at);
    }

    public function trainerIndex(Request $request, string $id)
    {
        $rel = CoachingScope::trainerClient($request->user(), $id, self::PROGRESS);
        if (! $rel->share_progress) {
            return ['shared' => false, 'photos' => []];
        }
        $photos = $this->sharedWith($rel)->orderByDesc('taken_on')->orderByDesc('id')->get();
        if ($photos->isNotEmpty()) {
            Access::audit($request->user(), 'progress_photo.viewed', $rel, ['count' => $photos->count()]);
        }

        return ['shared' => true, 'photos' => $photos];
    }

    public function file(Request $request, string $id)
    {
        $photo = ProgressPhoto::findOrFail($id);
        if ($request->user()->role === 'client') {
            abort_unless($photo->client_id === Access::client($request->user())->id, 404);
        } else {
            abort_unless($photo->shared_relationship_id, 404);
            $rel = CoachingScope::trainerClient($request->user(), $photo->shared_relationship_id, self::PROGRESS);
            abort_unless($rel->share_progress && $this->sharedWith($rel)->whereKey($id)->exists(), 404);
        }

        return CoachingScope::file($photo->path);
    }

    // ---- meal photos ----

    private function purge($query): void
    {
        foreach ($query->get() as $photo) {
            Storage::disk('local')->delete($photo->path);
            $photo->delete();
        }
    }

    public function mealPhotos(Request $request)
    {
        $client = Access::client($request->user());
        // A meal deleted elsewhere leaves a detached row behind; remove its file now.
        $this->purge(MealPhoto::where('client_id', $client->id)->whereNull('meal_id'));

        return MealPhoto::where('client_id', $client->id)->latest()->limit(300)->get();
    }

    public function addMealPhoto(Request $request, string $id)
    {
        $client = Access::client($request->user());
        CoachingScope::clientFeature($request->user(), self::MEAL);
        $meal = Meal::where('client_id', $client->id)->findOrFail($id);
        $request->validate(['photo' => self::IMAGE]);
        abort_if(MealPhoto::where('meal_id', $meal->id)->count() >= 4, 422, 'A meal can hold up to 4 photos.');
        $photo = MealPhoto::create(['client_id' => $client->id, 'meal_id' => $meal->id, 'path' => $request->file('photo')->store("meals/{$client->id}", 'local')]);

        return response()->json($photo, 201);
    }

    public function deleteMealPhoto(Request $request, string $id)
    {
        MealPhoto::where('client_id', Access::client($request->user())->id)->findOrFail($id);
        $this->purge(MealPhoto::whereKey($id));

        return response()->noContent();
    }

    /** Deletes a meal together with its stored photos. */
    public function deleteMeal(Request $request, string $id)
    {
        $meal = Meal::where('client_id', Access::client($request->user())->id)->findOrFail($id);
        DB::transaction(function () use ($meal) {
            $this->purge(MealPhoto::where('meal_id', $meal->id));
            $meal->delete();
        });

        return response()->noContent();
    }

    public function trainerMealPhotos(Request $request, string $id)
    {
        $rel = CoachingScope::trainerClient($request->user(), $id, self::MEAL);

        return $rel->share_nutrition
            ? MealPhoto::where('client_id', $rel->client_id)->whereNotNull('meal_id')->latest()->limit(200)->get()
            : [];
    }

    public function mealFile(Request $request, string $id)
    {
        $photo = MealPhoto::whereNotNull('meal_id')->findOrFail($id);
        $user = $request->user();
        if ($user->role === 'client') {
            abort_unless($photo->client_id === Access::client($user)->id, 404);
        } else {
            $rel = Relationship::where('trainer_id', Access::trainer($user)->id)->where('client_id', $photo->client_id)
                ->where('status', 'active')->where('share_nutrition', true)->firstOrFail();
            CoachingScope::trainerClient($user, $rel->id, self::MEAL);
        }

        return CoachingScope::file($photo->path);
    }
}
