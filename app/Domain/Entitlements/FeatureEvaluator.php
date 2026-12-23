<?php

namespace App\Domain\Entitlements;

use App\Domain\Access;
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
        $result = fn (bool $enabled, string $reason, string $source) => [
            'feature_key' => $key, 'enabled' => $enabled, 'reason_code' => $reason, 'effective_source' => $source,
        ];

        if (! $feature) {
            return $result(false, 'unknown_feature', 'registry');
        }
        if (! Access::operational($trainer)) {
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
        $needs = config('providers.requires')[$key] ?? null;
        if ($needs && ! config($needs)) {
            return $result(false, 'provider_not_configured', 'provider');
        }

        $override = TrainerFeatureOverride::where('trainer_id', $trainer->id)->where('feature_id', $feature->id)->first();
        if ($override && (! $override->expires_at || $override->expires_at->isFuture())) {
            $on = $override->state === 'enable';

            return $result($on, $on ? 'ok' : 'trainer_override_disabled', 'trainer_override');
        }

        $planId = TrainerSubscription::where('trainer_id', $trainer->id)->whereIn('state', ['active', 'trial'])->latest()->value('plan_id');
        $plan = $planId ? PlanFeature::where('plan_id', $planId)->where('feature_id', $feature->id)->first() : null;
        if ($plan) {
            return $result($plan->enabled, $plan->enabled ? 'ok' : 'not_in_plan', 'plan');
        }

        return $result($feature->default_enabled, $feature->default_enabled ? 'ok' : 'not_in_plan', 'default');
    }

    public function all(TrainerProfile $trainer): array
    {
        return Feature::orderBy('category')->orderBy('key')->get()
            ->map(fn (Feature $f) => $this->decide($trainer, $f->key) + ['label' => $f->label, 'category' => $f->category, 'released' => $f->released])
            ->all();
    }

    public function require(TrainerProfile $trainer, string $key): void
    {
        abort_unless($this->decide($trainer, $key)['enabled'], 403, 'This feature is not available.');
    }
}
