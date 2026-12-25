<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Ai\Provider;
use App\Domain\Ai\Quota;
use App\Models\AiQuota;
use App\Models\AiRequest;
use App\Models\PlatformPlan;
use App\Models\SmartAiNote;
use App\Models\TrainerProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Operational metadata only: prompts, photos and drafts are never exposed to administrators. */
class AiAdminController extends Controller
{
    public function usage(Request $request, Provider $provider)
    {
        $data = $request->validate(['month' => 'nullable|date_format:Y-m']);
        $month = $data['month'] ?? Quota::period();
        $base = AiRequest::where('quota_period', $month);
        $sums = 'count(*) as requests, coalesce(sum(tokens_in),0) as tokens_in, coalesce(sum(tokens_out),0) as tokens_out, coalesce(sum(cache_hit),0) as cache_hits, round(avg(latency_ms)) as avg_latency_ms,'
            ." sum(state = 'failed') as failed, sum(state = 'approved') as approved, sum(state = 'rejected') as rejected, sum(state = 'needs_review') as pending";
        $trainers = TrainerProfile::orderBy('display_name')->limit(500)->get();
        $byTrainer = (clone $base)->selectRaw("trainer_id, $sums")->groupBy('trainer_id')->get()->keyBy('trainer_id');
        $used = DB::table('ai_usage')->where('period', $month)->pluck('used', 'trainer_id');
        $from = Carbon::parse($month.'-01', 'UTC')->startOfDay();
        $smartFood = SmartAiNote::where('type', 'food')->where('created_at', '>=', $from)->where('created_at', '<', $from->copy()->addMonth())
            ->selectRaw('count(*) as requests, coalesce(sum(cache_hit),0) as cache_hits, coalesce(sum(tokens_in),0) as tokens_in, coalesce(sum(tokens_out),0) as tokens_out, round(avg(latency_ms)) as avg_latency_ms')->first();

        $smartTypes = SmartAiNote::where('created_at', '>=', $from)->where('created_at', '<', $from->copy()->addMonth())
            ->selectRaw('type, count(*) as requests, coalesce(sum(cache_hit),0) as cache_hits, coalesce(sum(tokens_in),0) as tokens_in, coalesce(sum(tokens_out),0) as tokens_out, round(avg(latency_ms)) as avg_latency_ms')
            ->groupBy('type')->orderBy('type')->get();

        return [
            'month' => $month,
            'provider' => ['configured' => $provider->configured(), 'host' => $provider->name(), 'model' => $provider->textModel(), 'vision_model' => $provider->visionModel()],
            'totals' => (clone $base)->selectRaw($sums)->first(),
            'smart_ai_food' => $smartFood,
            'smart_ai_by_type' => $smartTypes,
            'by_feature' => (clone $base)->selectRaw("feature, $sums")->groupBy('feature')->orderBy('feature')->get(),
            'trainers' => $trainers->map(fn ($t) => ['id' => $t->id, 'name' => $t->display_name, 'used' => (int) ($used[$t->id] ?? 0),
                'quota' => Quota::limit($t), 'override' => AiQuota::where('scope', 'trainer')->where('scope_id', $t->id)->value('monthly_limit'),
                'stats' => $byTrainer->get($t->id)]),
            'plans' => PlatformPlan::orderBy('name')->get(['id', 'name'])->map(fn ($p) => $p->toArray()
                + ['limit' => AiQuota::where('scope', 'plan')->where('scope_id', $p->id)->value('monthly_limit')]),
            'default_limit' => AiQuota::where('scope', 'default')->value('monthly_limit') ?? config('ai.default_monthly_quota'),
            'failures' => (clone $base)->with('trainer:id,display_name')->whereNotNull('error_code')->latest()->limit(50)->get()
                ->map(fn ($r) => ['id' => $r->id, 'feature' => $r->feature, 'state' => $r->state, 'error_code' => $r->error_code,
                    'trainer' => $r->trainer->display_name, 'created_at' => $r->created_at]),
        ];
    }

    public function quota(Request $request)
    {
        $data = $request->validate([
            'scope' => 'required|in:default,plan,trainer', 'scope_id' => 'required_unless:scope,default|nullable|string|max:26',
            'monthly_limit' => 'present|nullable|integer|between:0,1000000', 'reason' => 'required|string|max:255',
        ]);
        $id = $data['scope'] === 'default' ? '' : $data['scope_id'];
        if ($data['scope'] !== 'default') {
            abort_unless(($data['scope'] === 'plan' ? PlatformPlan::class : TrainerProfile::class)::whereKey($id)->exists(), 422, 'Unknown plan or trainer.');
        }
        $match = ['scope' => $data['scope'], 'scope_id' => $id];
        $before = AiQuota::where($match)->value('monthly_limit');
        if ($data['monthly_limit'] === null) {
            AiQuota::where($match)->delete();
        } else {
            AiQuota::updateOrCreate($match, ['monthly_limit' => $data['monthly_limit']]);
        }
        Access::audit($request->user(), 'ai.quota', null, $data + ['before' => $before]);

        return response()->noContent();
    }
}
