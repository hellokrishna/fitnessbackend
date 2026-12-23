<?php

namespace App\Http\Controllers\Coaching;

use App\Domain\Access;
use App\Domain\Account\Photo;
use App\Http\Controllers\Controller;
use App\Models\CatalogCategory;
use App\Models\Exercise;
use App\Models\ExerciseGuide;
use App\Models\Food;
use App\Models\Machine;
use App\Models\Program;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Pictures, categories and deletion for the global exercise, machine and food catalog. */
class CatalogController extends Controller
{
    private const MODELS = ['exercises' => Exercise::class, 'machines' => Machine::class, 'foods' => Food::class];

    private const OWNERS = ['exercises' => 'trainer_id', 'foods' => 'owner_user_id'];

    /** Public so plain <img> tags work; catalog pictures hold nothing personal. */
    public function image(Request $request, string $type, string $id)
    {
        $path = self::MODELS[$type]::findOrFail($id)->getAttributes()['image_path'] ?? null;
        abort_unless($path, 404);
        $file = str_starts_with($path, 'seed:')
            ? database_path('seeders/catalog-images/'.substr($path, 5))
            : Storage::disk('local')->path($path);
        abort_unless(is_file($file), 404);

        return response()->file($file, [
            'Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff',
            // A versioned address changes with the picture, so it can be kept for long.
            'Cache-Control' => $request->filled('v') ? 'public, max-age=31536000, immutable' : 'public, max-age=300',
        ]);
    }

    private function global(string $type, string $id)
    {
        $model = self::MODELS[$type];

        return isset(self::OWNERS[$type]) ? $model::whereNull(self::OWNERS[$type])->findOrFail($id) : $model::findOrFail($id);
    }

    private function forgetUpload(?string $path): void
    {
        if ($path && ! str_starts_with($path, 'seed:')) {
            Storage::disk('local')->delete($path);
        }
    }

    public function saveImage(Request $request, string $type, string $id)
    {
        $item = $this->global($type, $id);
        $request->validate(['image' => 'required|file|mimes:jpg,jpeg,png,webp|max:8192']);
        $path = 'catalog/'.Str::random(32).'.jpg';
        Storage::disk('local')->put($path, Photo::jpeg($request->file('image')->getRealPath(), 800));
        $this->forgetUpload($item->image_path);
        $item->forceFill(['image_path' => $path])->save();
        Access::audit($request->user(), "catalog.$type.image", $item);

        return $item;
    }

    public function removeImage(Request $request, string $type, string $id)
    {
        $item = $this->global($type, $id);
        $this->forgetUpload($item->image_path);
        $item->forceFill(['image_path' => null])->save();
        Access::audit($request->user(), "catalog.$type.image_removed", $item);

        return $item;
    }

    public function destroy(Request $request, string $type, string $id)
    {
        $item = $this->global($type, $id);
        // Trainers' programs and videos point at exercises, so a used one is hidden instead of removed.
        if ($type === 'exercises' && (ExerciseGuide::where('exercise_id', $id)->exists() || Program::where('days', 'like', "%$id%")->exists())) {
            $item->update(['status' => 'archived']);
            Access::audit($request->user(), 'catalog.exercises.archived', $item);

            return ['archived' => true];
        }
        $path = $item->image_path;
        $item->delete();
        $this->forgetUpload($path);
        Access::audit($request->user(), "catalog.$type.deleted", $item, ['name' => $item->name]);

        return ['archived' => false];
    }

    // ---- categories ----

    public function categories()
    {
        $counts = [];
        foreach (self::MODELS as $type => $model) {
            $counts[$type] = $model::whereNotNull('category')->when(isset(self::OWNERS[$type]), fn ($q) => $q->whereNull(self::OWNERS[$type]))
                ->selectRaw('lower(category) as name, count(*) as total')->groupByRaw('lower(category)')->pluck('total', 'name');
        }

        return CatalogCategory::orderBy('name')->get()->map(fn ($c) => $c->toArray() + ['items' => (int) ($counts[$c->type][Str::lower($c->name)] ?? 0)]);
    }

    public function saveCategory(Request $request, ?string $id = null)
    {
        $category = $id ? CatalogCategory::findOrFail($id) : new CatalogCategory($request->validate(['type' => 'required|in:exercises,machines,foods']));
        $name = trim($request->validate(['name' => 'required|string|max:60'])['name']);
        abort_if(CatalogCategory::where('type', $category->type)->whereRaw('lower(name) = ?', [Str::lower($name)])
            ->when($id, fn ($q) => $q->whereKeyNot($id))->exists(), 422, 'That category already exists.');

        DB::transaction(function () use ($category, $name) {
            // Renaming carries every item along.
            if ($category->exists) {
                self::MODELS[$category->type]::where('category', $category->name)->update(['category' => $name]);
            }
            $category->fill(['name' => $name])->save();
        });
        Access::audit($request->user(), 'catalog.category.saved', $category, ['name' => $name]);

        return $category;
    }

    public function destroyCategory(Request $request, string $id)
    {
        $category = CatalogCategory::findOrFail($id);
        $used = self::MODELS[$category->type]::where('category', $category->name)->count();
        abort_if($used > 0, 409, "$used item(s) use this category. Move or delete them first.");
        $category->delete();
        Access::audit($request->user(), 'catalog.category.deleted', $category, ['name' => $category->name]);

        return response()->noContent();
    }

    // ---- what a trainer picks from ----

    public function foods(Request $request)
    {
        Access::trainer($request->user());

        return Food::whereNull('owner_user_id')->where('status', 'published')->orderBy('name')->limit(1000)->get();
    }
}
