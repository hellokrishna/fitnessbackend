<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Ai\AiFailure;
use App\Domain\Ai\AiService;
use App\Domain\Ai\Modules\EquipmentFiltering;
use App\Domain\Ai\Modules\RecordsModule;
use App\Domain\Ai\Modules\SmartClientAlerts;
use App\Domain\Ai\Provider;
use App\Domain\Ai\Quota;
use App\Models\AiConsent;
use App\Models\AiReminder;
use App\Models\AiRequest;
use App\Models\ClientPackage;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\Workout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AiController extends Controller
{
    public function __construct(private AiService $ai, private Provider $provider) {}

    // ---- trainer ----

    public function overview(Request $request)
    {
        $t = Access::trainer($request->user());
        $this->ai->expireStale();
        $active = Relationship::where('trainer_id', $t->id)->where('status', 'active');
        $rels = (clone $active)->with('client.user:id,name')->get()->keyBy('id');
        $consents = AiConsent::granted()->whereIn('client_id', (clone $active)->select('client_id'))
            ->whereIn('purpose', ['coaching_data', 'reminders'])->get(['client_id', 'purpose'])->groupBy('client_id');

        return [
            'configured' => $this->provider->configured(),
            'usage' => Quota::summary($t),
            'features' => $this->ai->decisions($t, array_values(array_diff(array_keys(AiService::MODULES), ['ai.food_recognition']))),
            'clients' => $rels->map(fn ($r) => ['id' => $r->id, 'name' => $r->client->user->name, 'ai_consent' => $consents->get($r->client_id, collect())->contains('purpose', 'coaching_data'),
                'reminder_consent' => $consents->get($r->client_id, collect())->contains('purpose', 'reminders')])->values(),
            'programs' => Program::where('trainer_id', $t->id)->latest()->get(['id', 'name']),
            'workouts' => Workout::whereIn('relationship_id', $rels->keys())->whereIn('status', ['scheduled', 'missed'])
                ->where('scheduled_date', '>=', now()->subDays(30)->toDateString())->orderBy('scheduled_date')->limit(100)->get(['id', 'relationship_id', 'scheduled_date', 'title', 'status'])
                ->map(fn ($w) => ['id' => $w->id, 'label' => $rels->get($w->relationship_id)->client->user->name
                    ." · {$w->scheduled_date->toDateString()} · {$w->title} ({$w->status})"])->values(),
            'requests' => AiRequest::where('user_id', $request->user()->id)->latest()->orderByDesc('id')->limit(30)->get()
                ->map(fn ($r) => $r->only(['id', 'feature', 'state', 'error_code', 'created_at'])),
        ];
    }

    public function submit(Request $request)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate([
            'feature' => 'required|string|in:'.implode(',', array_keys(AiService::MODULES)),
            'input' => 'present|array', 'idempotency_key' => 'required|string|max:64',
        ]);
        $module = AiService::module($data['feature']);
        abort_unless($module::ACTOR === 'trainer', 403);
        $rules = collect($module->rules())->mapWithKeys(fn ($rule, $k) => ["input.$k" => $rule])->all();
        $input = $rules ? ($request->validate($rules)['input'] ?? []) : [];

        return response()->json($this->ai->present($this->ai->submit($request->user(), $t, $data['feature'], $input, $data['idempotency_key'])), 201);
    }

    private function own(Request $request, string $id): AiRequest
    {
        if ($request->user()->role === 'trainer') {
            Access::trainer($request->user());
        }

        return AiRequest::where('user_id', $request->user()->id)->findOrFail($id);
    }

    public function show(Request $request, string $id)
    {
        return $this->ai->present($this->own($request, $id));
    }

    public function approve(Request $request, string $id)
    {
        $data = $request->validate([
            'output' => 'nullable|array', 'share' => 'boolean', 'choice' => 'nullable|integer|between:0,2', 'start_date' => 'nullable|date',
            'meal_type' => 'nullable|in:breakfast,lunch,dinner,snack,other', 'eaten_on' => 'nullable|date|before_or_equal:tomorrow',
        ]);
        // The reviewer's edits are validated field by field by the module, not here.
        $edited = $request->has('output') ? $request->input('output') : null;
        unset($data['output']);

        return $this->ai->present($this->ai->approve($this->own($request, $id), $request->user(), $edited, $data));
    }

    public function reject(Request $request, string $id)
    {
        return $this->ai->present($this->ai->reject($this->own($request, $id), $request->user()));
    }

    public function cancel(Request $request, string $id)
    {
        return $this->ai->present($this->ai->cancel($this->own($request, $id)));
    }

    // ---- deterministic fallbacks (no provider, no quota) ----

    public function alertRules(Request $request)
    {
        return array_map(fn ($r) => ['relationship_id' => $r['relationship_id'], 'name' => $r['name'], 'signals' => array_values($r['signals'])],
            SmartClientAlerts::signals(Access::trainer($request->user())->id));
    }

    public function metrics(Request $request)
    {
        $data = $request->validate(['relationship_id' => 'required|string', 'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        $rel = Access::relationship($request->user(), $data['relationship_id'], true);

        return RecordsModule::metrics($rel, $data['from'], $data['to'])['metrics'];
    }

    public function equipmentMatch(Request $request)
    {
        $t = Access::trainer($request->user());
        $input = $request->validate((new EquipmentFiltering)->rules());

        try {
            return (new EquipmentFiltering)->match(new AiRequest(['trainer_id' => $t->id, 'input' => $input]));
        } catch (AiFailure $e) {
            abort($e->errorCode === 'record_unavailable' ? 404 : 422, $e->getMessage());
        }
    }

    // ---- client ----

    public function clientOverview(Request $request)
    {
        $client = Access::client($request->user());
        $rel = Relationship::where('client_id', $client->id)->where('status', 'active')->first();
        $enabled = $rel ? collect($this->ai->decisions($rel->trainer, array_keys(AiService::MODULES)))->where('enabled', true)->pluck('feature_key') : collect();
        $consents = AiConsent::granted()->where('client_id', $client->id)->pluck('purpose');

        $food = $enabled->contains('ai.food_recognition');
        $premium = $food && ClientPackage::includesAiFood($client->id, $rel->trainer_id);

        return [
            'configured' => $this->provider->configured(),
            // Clients see availability only, never plan or override details.
            'food_recognition' => $premium,
            'food_needs_premium' => $food && ! $premium,
            'any_ai' => $enabled->isNotEmpty(),
            'consents' => collect(AiConsent::PURPOSES)->mapWithKeys(fn ($p) => [$p => $consents->contains($p)]),
            'drafts' => AiRequest::where('user_id', $request->user()->id)->where('state', 'needs_review')->latest()->limit(5)->get()
                ->map(fn ($r) => $this->ai->present($r)),
        ];
    }

    public function consent(Request $request)
    {
        $client = Access::client($request->user());
        $data = $request->validate(['purpose' => 'required|in:'.implode(',', AiConsent::PURPOSES), 'granted' => 'required|boolean']);
        DB::transaction(function () use ($request, $client, $data) {
            AiConsent::updateOrCreate(['client_id' => $client->id, 'purpose' => $data['purpose']],
                $data['granted'] ? ['granted_at' => now(), 'revoked_at' => null] : ['revoked_at' => now()]);
            if (! $data['granted'] && $data['purpose'] === 'reminders') {
                AiReminder::whereIn('relationship_id', Relationship::where('client_id', $client->id)->select('id'))->update(['active' => false]);
            }
            Access::audit($request->user(), $data['granted'] ? 'ai.consent_granted' : 'ai.consent_revoked', $client, ['purpose' => $data['purpose']]);
        });

        return $this->clientOverview($request);
    }

    public function food(Request $request)
    {
        $client = Access::client($request->user());
        $data = $request->validate(['photo' => 'required|file|mimes:jpg,jpeg,png,webp|max:5120', 'idempotency_key' => 'required|string|max:64']);
        $rel = Relationship::where('client_id', $client->id)->where('status', 'active')->first();
        abort_unless($rel, 403, 'This feature is not available.');
        $result = $this->ai->submit($request->user(), TrainerProfile::findOrFail($rel->trainer_id), 'ai.food_recognition', [], $data['idempotency_key'],
            $client->id, self::sanitisedJpeg($request->file('photo')->getRealPath()));

        return response()->json($this->ai->present($result), 201);
    }

    /** Re-encodes the upload: only pixels are kept (no EXIF location or device data) and the size is bounded. */
    public static function sanitisedJpeg(string $path): string
    {
        [$width, $height] = @getimagesize($path) ?: [0, 0];
        abort_unless($width > 0 && $height > 0 && $width * $height <= 40_000_000, 422, 'That photo could not be read or is too large.');
        $image = @imagecreatefromstring(file_get_contents($path));
        abort_unless($image, 422, 'That photo could not be read.');
        $orientation = function_exists('exif_read_data') ? (@exif_read_data($path)['Orientation'] ?? 1) : 1;
        if ($angle = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0) {
            $image = imagerotate($image, $angle, 0);
        }
        $max = max(320, min(2048, (int) config('ai.image_max_px', 768)));
        if (max(imagesx($image), imagesy($image)) > $max) {
            $image = imagescale($image, imagesx($image) >= imagesy($image) ? $max : (int) round($max * imagesx($image) / imagesy($image)));
        }
        ob_start();
        imagejpeg($image, null, 70);

        return ob_get_clean();
    }
}
