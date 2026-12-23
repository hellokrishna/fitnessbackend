<?php

namespace App\Domain\Ai\Modules;

use App\Domain\Ai\AiFailure;
use App\Models\AiConsent;
use App\Models\AiRequest;
use App\Models\Exercise;
use App\Models\Program;
use App\Models\Relationship;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** One independently gated AI feature: what data it may use, what it may return and what approval creates. */
abstract class Module
{
    public const ACTOR = 'trainer';

    public const VERSION = 'v1';

    private ?array $names = null;

    /** Request parameter validation rules. */
    abstract public function rules(): array;

    /**
     * Re-checks ownership and consent, then returns the minimum data for the provider.
     * Runs at submit, at execution and again before publishing.
     */
    abstract public function context(AiRequest $request): array;

    abstract public function instructions(): string;

    /** Returns only known, legal fields. $draft is true for provider output, false for the reviewer's edits. */
    abstract public function validate(array $output, array $context, AiRequest $request, bool $draft): array;

    /** Creates real records from approved content. Never called without a human reviewer. */
    public function publish(AiRequest $request, array $output, array $decision, User $reviewer): ?Model
    {
        return null;
    }

    /** ID => human label, so the reviewer never has to read raw identifiers. */
    public function labels(AiRequest $request, array $output): array
    {
        return [];
    }

    // ---- shared helpers ----

    protected function check(array $output, array $rules): array
    {
        try {
            return Validator::make($output, $rules)->validate();
        } catch (ValidationException $e) {
            throw AiFailure::invalid('Invalid draft: '.collect($e->errors())->flatten()->first());
        }
    }

    protected function relationship(AiRequest $request, string $id, bool $needsConsent = true): Relationship
    {
        $rel = Relationship::whereKey($id)->where('trainer_id', $request->trainer_id)->first();
        if (! $rel || $rel->status !== 'active') {
            throw new AiFailure('connection_inactive');
        }
        if ($needsConsent && ! AiConsent::has($rel->client_id, 'coaching_data')) {
            throw new AiFailure('client_ai_consent_missing');
        }

        return $rel;
    }

    protected function program(AiRequest $request, string $id): Program
    {
        return Program::where('trainer_id', $request->trainer_id)->find($id) ?? throw new AiFailure('record_unavailable');
    }

    protected function catalog(AiRequest $request)
    {
        return Exercise::where(fn ($w) => $w->whereNull('trainer_id')->orWhere('trainer_id', $request->trainer_id))
            ->where('status', 'published')->orderBy('name')->limit(200)->get();
    }

    protected function equipmentList(?string $text): array
    {
        return array_values(array_filter(array_map(fn ($s) => mb_strtolower(trim($s)), explode(',', (string) $text))));
    }

    /** Bodyweight work is always possible; otherwise the equipment must be listed. An empty list means no restriction. */
    protected function usable(?string $equipment, array $available): bool
    {
        $need = mb_strtolower(trim((string) $equipment));

        return $available === [] || $need === '' || $need === 'bodyweight' || in_array($need, $available, true);
    }

    /** Free text is stripped of names, emails and phone numbers before it can reach the provider. */
    protected function clean(?string $text, AiRequest $request): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }
        $this->names ??= User::whereIn('id', Relationship::where('trainer_id', $request->trainer_id)
            ->join('client_profiles', 'client_profiles.id', '=', 'relationships.client_id')->select('client_profiles.user_id'))
            ->pluck('name')->push($request->trainer->user->name, $request->trainer->display_name, $request->user->name)->all();
        $all = $this->names;
        $text = preg_replace(['/[\w.+-]+@[\w-]+\.[\w.-]+/u', '/(?<![\d-])\+?\d(?:[ -]?\d){8,14}(?![\d-])/'], ['[email]', '[phone]'], $text);
        foreach ($all as $name) {
            foreach (array_merge([$name], preg_split('/\s+/', (string) $name)) as $part) {
                if (mb_strlen($part) >= 3) {
                    $text = preg_replace('/(?<!\pL)'.preg_quote($part, '/').'(?!\pL)/iu', '[name]', $text);
                }
            }
        }

        return $text;
    }

    /** Actual logged sets per exercise, newest session first. */
    protected function history(Relationship $rel, int $sessions = 5): array
    {
        $history = [];
        foreach (Workout::with('logs')->where('relationship_id', $rel->id)->whereIn('status', ['completed', 'partial'])
            ->orderByDesc('completed_at')->limit(30)->get() as $workout) {
            foreach ($workout->exercises as $i => $e) {
                $id = $e['exercise_id'];
                $sets = $workout->logs->where('exercise_index', $i)->where('status', 'completed')->sortBy('set_index')->values()
                    ->map(fn ($l) => array_filter($l->only(['reps', 'load', 'load_unit', 'duration_seconds', 'distance_meters']), fn ($v) => $v !== null))->all();
                if ($sets && count($history[$id] ?? []) < $sessions) {
                    $history[$id][] = ['date' => $workout->completed_at?->toDateString(), 'sets' => $sets];
                }
            }
        }

        return $history;
    }

    protected function heaviest(array $sessions): array
    {
        $best = null;
        $unit = null;
        foreach ($sessions[0]['sets'] ?? [] as $set) {
            if (isset($set['load']) && ($best === null || (float) $set['load'] > $best)) {
                $best = (float) $set['load'];
                $unit = $set['load_unit'] ?? 'kg';
            }
        }

        return [$best, $unit];
    }
}
