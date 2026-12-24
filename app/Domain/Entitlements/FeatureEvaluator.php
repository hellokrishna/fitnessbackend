<?php

namespace App\Domain\Entitlements;

use App\Domain\Access;
use App\Domain\Ai\Provider;
use App\Models\Feature;
use App\Models\PlanFeature;
use App\Models\TrainerFeatureOverride;
use App\Models\TrainerProfile;
use App\Models\TrainerSubscription;

/**
 * The only place a feature decision is made (spec §13.1). Priority:
 * account/commercial state > release and global kill switch > trainer override > plan > default.
 */
class FeatureEvaluator
{
    public function decide(TrainerProfile $trainer, string $key): array
    {
        $feature = Feature::where('key', $key)->first();
        if (! $feature) {
            return $this->result($key, false, 'unknown_feature', 'registry');
        }

        return $this->evaluate(
            $feature,
            Access::operational($trainer),
            fn () => TrainerFeatureOverride::where('trainer_id', $trainer->id)->where('feature_id', $feature->id)->first(),
            function () use ($trainer, $feature) {
                $planId = $this->planId($trainer);

                return $planId ? PlanFeature::where('plan_id', $planId)->where('feature_id', $feature->id)->first() : null;
            },
        );
    }

    /** Every feature at once, with a fixed number of queries: this runs on each /me request. */
    public function all(TrainerProfile $trainer, ?bool $operational = null): array
    {
        $operational ??= Access::operational($trainer);
        $overrides = $operational ? TrainerFeatureOverride::where('trainer_id', $trainer->id)->get()->keyBy('feature_id') : collect();
        $planId = $operational ? $this->planId($trainer) : null;
        $plan = $planId ? PlanFeature::where('plan_id', $planId)->get()->keyBy('feature_id') : collect();

        return Feature::orderBy('category')->orderBy('key')->get()
            ->map(fn (Feature $f) => $this->evaluate($f, $operational, fn () => $overrides->get($f->id), fn () => $plan->get($f->id))
                + ['label' => $f->label, 'category' => $f->category, 'released' => $f->released])
            ->all();
    }

    public function require(TrainerProfile $trainer, string $key): void
    {
        abort_unless($this->decide($trainer, $key)['enabled'], 403, 'This feature is not available.');
    }

    private function planId(TrainerProfile $trainer): mixed
    {
        return TrainerSubscription::where('trainer_id', $trainer->id)->whereIn('state', ['active', 'trial'])->latest()->value('plan_id');
    }

    /** The override and plan row are passed as closures, so a single check only queries what it reaches. */
    private function evaluate(Feature $feature, bool $operational, \Closure $override, \Closure $plan): array
    {
        $result = fn (bool $enabled, string $reason, string $source) => $this->result($feature->key, $enabled, $reason, $source);

        if (! $operational) {
            return $result(false, 'trainer_not_operational', 'account');
        }
        if (! $feature->released) {
            return $result(false, 'not_released', 'registry');
        }
        if (! $feature->global_enabled) {
            return $result(false, 'global_disabled', 'global');
        }
        // A module that needs an external provider stays off until that provider is configured.
        // Keys contain dots, so index the array: config("providers.requires.ai.x") would look for nested arrays.
        $needs = config('providers.requires')[$feature->key] ?? null;
        if (str_starts_with($feature->key, 'ai.') && ! app(Provider::class)->configured()) {
            return $result(false, 'provider_not_configured', 'provider');
        }
        if ($needs && ! config($needs)) {
            return $result(false, 'provider_not_configured', 'provider');
        }

        $forced = $override();
        if ($forced && (! $forced->expires_at || $forced->expires_at->isFuture())) {
            $on = $forced->state === 'enable';

            return $result($on, $on ? 'ok' : 'trainer_override_disabled', 'trainer_override');
        }

        $row = $plan();
        if ($row) {
            return $result($row->enabled, $row->enabled ? 'ok' : 'not_in_plan', 'plan');
        }

        return $result($feature->default_enabled, $feature->default_enabled ? 'ok' : 'not_in_plan', 'default');
    }

    private function result(string $key, bool $enabled, string $reason, string $source): array
    {
        return ['feature_key' => $key, 'enabled' => $enabled, 'reason_code' => $reason, 'effective_source' => $source];
    }
}
