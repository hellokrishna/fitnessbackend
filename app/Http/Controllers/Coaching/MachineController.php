<?php

namespace App\Http\Controllers\Coaching;

use App\Domain\Access;
use App\Http\Controllers\CatalogRules;
use App\Http\Controllers\Controller;
use App\Models\Exercise;
use App\Models\Food;
use App\Models\Machine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Global machine catalog with exercise mapping, and validated CSV import for exercises and foods. */
class MachineController extends Controller
{
    private const COLUMNS = [
        'exercises' => ['name', 'category', 'tracking_type', 'muscle_group', 'equipment', 'instructions', 'media_url'],
        'foods' => ['name', 'serving_label', 'kcal', 'protein_g', 'carbs_g', 'fat_g', 'source', 'category'],
    ];

    private const MAX_ROWS = 500;

    public function index()
    {
        return [
            'machines' => Machine::with('exercises:id,name,image_path')->whereNull('trainer_id')->orderBy('name')->get(),
            'exercises' => Exercise::whereNull('trainer_id')->where('status', 'published')->orderBy('name')->get(['id', 'name']),
        ];
    }

    public function save(Request $request, ?string $id = null)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120', 'brand' => 'nullable|string|max:80', 'model' => 'nullable|string|max:80',
            'category' => ['nullable', CatalogRules::category('machines')], 'instructions' => 'nullable|string|max:3000', 'equipment_tags' => 'nullable|string|max:255',
            'media_url' => 'nullable|url:https|max:500', 'status' => 'required|in:draft,published,archived',
            'exercise_ids' => 'present|array|max:100', 'exercise_ids.*' => 'string|distinct',
        ]);
        $ids = $data['exercise_ids'];
        unset($data['exercise_ids']);
        abort_if(Exercise::whereIn('id', $ids)->whereNull('trainer_id')->count() !== count($ids), 422, 'Only global exercises can be mapped to a machine.');
        $machine = $id ? Machine::whereNull('trainer_id')->findOrFail($id) : new Machine;
        abort_if(Machine::whereNull('trainer_id')->where('name', $data['name'])->where('brand', $data['brand'] ?? null)->where('model', $data['model'] ?? null)
            ->when($id, fn ($q) => $q->whereKeyNot($id))->exists(), 422, 'A machine with this name, brand and model already exists.');

        DB::transaction(function () use ($machine, $data, $ids, $request) {
            $machine->fill($data)->save();
            $machine->exercises()->sync($ids);
            Access::audit($request->user(), 'machine.saved', $machine, ['status' => $machine->status]);
        });

        return $machine->load('exercises:id,name');
    }

    public function trainerIndex(Request $request)
    {
        $trainer = Access::trainer($request->user());

        return Machine::with('exercises:id,name')->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('trainer_id')->orWhere('trainer_id', $trainer->id))
            ->orderBy('name')->get();
    }

    /** A private machine the trainer can name themselves, then attach catalog or custom exercises. */
    public function trainerSave(Request $request)
    {
        $trainer = Access::trainer($request->user());
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'category' => 'nullable|string|max:60',
            'exercise_ids' => 'nullable|array|max:100',
            'exercise_ids.*' => 'string|distinct',
        ]);
        $ids = $data['exercise_ids'] ?? [];
        abort_if($ids && Exercise::whereIn('id', $ids)->where(fn ($q) => $q->whereNull('trainer_id')->orWhere('trainer_id', $trainer->id))
            ->where('status', 'published')->count() !== count($ids), 422, 'A selected exercise is unavailable.');
        abort_if(Machine::where('trainer_id', $trainer->id)->where('name', $data['name'])->exists(), 422, 'You already have a machine with this name.');

        $machine = Machine::create([
            'trainer_id' => $trainer->id, 'name' => $data['name'], 'category' => $data['category'] ?? null, 'status' => 'published',
        ]);
        if ($ids) {
            $machine->exercises()->sync($ids);
        }
        Access::audit($request->user(), 'machine.saved', $machine, ['status' => $machine->status]);

        return $machine->load('exercises:id,name');
    }

    private function key(string $type, array $row): string
    {
        return Str::lower(trim($row['name'] ?? '')).($type === 'foods' ? '|'.Str::lower(trim($row['serving_label'] ?? '')) : '');
    }

    /** Every row with its errors and duplicate flag. Preview and import share this so they cannot disagree. */
    private function parse(Request $request, string $type): array
    {
        $request->validate(['file' => 'required|file|max:1024|extensions:csv,txt']);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $request->file('file')->get());
        abort_unless(mb_check_encoding($content, 'UTF-8'), 422, 'Save the file as CSV with UTF-8 encoding.');
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);
        $header = array_map(fn ($h) => Str::lower(trim((string) $h)), fgetcsv($stream, escape: '') ?: []);
        $columns = self::COLUMNS[$type];
        $required = $type === 'foods' ? ['name', 'serving_label', 'source'] : ['name', 'category', 'tracking_type'];
        $missing = array_diff($required, $header);
        abort_if($missing, 422, 'Missing column(s): '.implode(', ', $missing));
        $unknown = array_diff($header, $columns);
        abort_if($unknown, 422, 'Unknown column(s): '.implode(', ', $unknown));
        abort_if(count($header) !== count(array_unique($header)), 422, 'A column appears more than once.');

        $rules = $type === 'foods' ? ['source' => 'required|string|max:190'] + CatalogRules::food() : CatalogRules::exercise();
        $existing = ($type === 'foods' ? Food::whereNull('owner_user_id')->get(['name', 'serving_label']) : Exercise::whereNull('trainer_id')->get(['name']))
            ->mapWithKeys(fn ($m) => [$this->key($type, $m->toArray()) => true])->all();
        $seen = [];
        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($stream, escape: '')) !== false) {
            $line++;
            if ($cells === [null]) {
                continue; // blank line
            }
            abort_if(count($rows) >= self::MAX_ROWS, 422, 'Import at most '.self::MAX_ROWS.' rows at a time.');
            if (count($cells) !== count($header)) {
                $rows[] = ['line' => $line, 'data' => ['name' => $cells[0] ?? ''], 'errors' => ['Wrong number of columns.'], 'duplicate' => null];

                continue;
            }
            $data = array_map(fn ($v) => trim($v) === '' ? null : trim($v), array_combine($header, $cells));
            $errors = Validator::make($data, $rules)->errors()->all();
            $key = $this->key($type, $data);
            $duplicate = isset($existing[$key]) ? 'Already in the catalog' : (isset($seen[$key]) ? "Repeats line {$seen[$key]}" : null);
            if (! $errors) {
                $seen[$key] ??= $line;
            }
            $rows[] = ['line' => $line, 'data' => $data, 'errors' => $errors, 'duplicate' => $duplicate];
        }
        fclose($stream);
        abort_unless($rows, 422, 'The file has no data rows.');

        return $rows;
    }

    private function summary(array $rows): array
    {
        $ready = array_filter($rows, fn ($r) => ! $r['errors'] && ! $r['duplicate']);

        return ['total' => count($rows), 'ready' => count($ready), 'invalid' => count(array_filter($rows, fn ($r) => $r['errors'])),
            'duplicates' => count(array_filter($rows, fn ($r) => ! $r['errors'] && $r['duplicate']))];
    }

    public function preview(Request $request, string $type)
    {
        $rows = $this->parse($request, $type);

        return $this->summary($rows) + ['rows' => $rows];
    }

    public function import(Request $request, string $type)
    {
        $status = $request->validate(['status' => 'required|in:draft,published'])['status'];

        return DB::transaction(function () use ($request, $type, $status) {
            $rows = $this->parse($request, $type);
            $model = $type === 'foods' ? Food::class : Exercise::class;
            $imported = 0;
            foreach ($rows as $row) {
                if (! $row['errors'] && ! $row['duplicate']) {
                    $model::create($row['data'] + ['status' => $status]);
                    $imported++;
                }
            }
            Access::audit($request->user(), "catalog.$type.imported", null, ['imported' => $imported, 'total' => count($rows), 'status' => $status]);

            return $this->summary($rows) + ['imported' => $imported];
        });
    }
}
