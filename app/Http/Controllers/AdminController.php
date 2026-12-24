<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Billing;
use App\Domain\Entitlements\FeatureEvaluator;
use App\Models\AuditEvent;
use App\Models\CommissionEntry;
use App\Models\CommissionStatement;
use App\Models\Exercise;
use App\Models\Feature;
use App\Models\Food;
use App\Models\PlanFeature;
use App\Models\PlatformInvoice;
use App\Models\PlatformPlan;
use App\Models\Relationship;
use App\Models\SmartAiSubscription;
use App\Models\TrainerFeatureOverride;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Aggregates and support metadata only: no client health, food or chat content is exposed here. */
class AdminController extends Controller
{
    public function dashboard()
    {
        $submitted = PlatformInvoice::where('status', 'submitted')->count();

        return [
            'trainers' => TrainerProfile::selectRaw('review_state, count(*) as total')->groupBy('review_state')->pluck('total', 'review_state'),
            'clients' => User::where('role', 'client')->count(),
            'active_connections' => Relationship::where('status', 'active')->count(),
            'invoices_to_review' => $submitted,
            'payments_to_review' => $submitted
                + SmartAiSubscription::where('status', 'submitted')->count()
                + CommissionStatement::where('status', 'submitted')->count(),
            // Approved payments only; a subscription that was later ended early was still paid for.
            'smart_ai_receipts_minor' => (int) SmartAiSubscription::whereIn('status', ['active', 'ended'])->sum('amount_minor'),
            'platform_receipts_minor' => (int) PlatformInvoice::where('status', 'paid')->sum('amount_minor'),
            'commission_accrued_minor' => (int) CommissionEntry::where('status', 'accrued')->sum('amount_minor'),
        ];
    }

    public function trainers(Request $request)
    {
        $request->validate(['q' => 'nullable|string|max:100']);
        $q = $request->string('q')->toString();

        $page = TrainerProfile::with('user:id,name,email,phone,status,photo_path')
            ->when($request->filled('review_state'), fn ($query) => $query->where('review_state', $request->review_state))
            ->when($q !== '', fn ($query) => $query->whereHas('user', fn ($u) => $u->where('name', 'like', "%$q%")->orWhere('email', 'like', "%$q%")))
            ->latest()->paginate(25);
        $states = Access::commercialStates($page->getCollection());

        return $page->through(fn ($t) => $t->toArray() + ['state' => $states->get($t->id), 'photo_url' => $t->user->photoUrl()]);
    }

    public function trainer(TrainerProfile $trainer, FeatureEvaluator $features)
    {
        $overrides = TrainerFeatureOverride::where('trainer_id', $trainer->id)->get()->keyBy('feature_id');
        $ids = Feature::pluck('id', 'key');

        return [
            'trainer' => $trainer->load('user:id,name,email,phone,status,photo_path'),
            'photo_url' => $trainer->user->photoUrl(),
            'commercial_state' => Access::commercialState($trainer),
            'features' => array_map(fn ($f) => $f + ['override' => $overrides->get($ids[$f['feature_key']])], $features->all($trainer)),
            'invoices' => PlatformInvoice::where('trainer_id', $trainer->id)->latest()->get(),
        ];
    }

    public function review(Request $request, TrainerProfile $trainer)
    {
        $data = $request->validate(['decision' => 'required|in:approved,rejected,suspended', 'reason' => 'required_unless:decision,approved|nullable|string|max:255']);
        $before = $trainer->review_state;
        abort_if($data['decision'] === 'approved' && ! in_array($before, ['submitted', 'under_review', 'suspended']), 409, 'This profile has not been submitted.');
        $trainer->update([
            'review_state' => $data['decision'],
            'review_note' => $data['reason'] ?? null,
            // Approval puts the profile on the public website. The trainer or an administrator can hide it later.
            ...($data['decision'] === 'approved' ? ['listed' => true] : []),
        ]);
        Access::audit($request->user(), 'trainer.review', $trainer, ['before' => $before, 'after' => $data['decision'], 'reason' => $data['reason'] ?? null]);
        Access::notify($trainer->user_id, "Your trainer profile is now {$data['decision']}", '/trainer/dashboard');

        return $trainer;
    }

    /** Administrators may take an approved profile off the public website. The trainer can show it again from Profile. */
    public function unlist(Request $request, TrainerProfile $trainer)
    {
        $trainer->update(['listed' => false]);
        Access::audit($request->user(), 'trainer.unlisted', $trainer);
        Access::notify($trainer->user_id, 'An administrator removed your profile from the public website', '/trainer/settings');

        return $trainer;
    }

    public function setOverride(Request $request, TrainerProfile $trainer)
    {
        $data = $request->validate([
            'feature_key' => 'required|exists:features,key', 'state' => 'required|in:inherit,enable,disable',
            'note' => 'required|string|max:255', 'expires_at' => 'nullable|date|after:now',
        ]);
        $feature = Feature::where('key', $data['feature_key'])->firstOrFail();
        $match = ['trainer_id' => $trainer->id, 'feature_id' => $feature->id];
        $before = TrainerFeatureOverride::where($match)->value('state') ?? 'inherit';
        if ($data['state'] === 'inherit') {
            TrainerFeatureOverride::where($match)->delete();
        } else {
            TrainerFeatureOverride::updateOrCreate($match, [
                'state' => $data['state'], 'note' => $data['note'], 'expires_at' => $data['expires_at'] ?? null, 'actor_id' => $request->user()->id,
            ]);
        }
        Access::audit($request->user(), 'feature.override', $trainer, ['feature' => $feature->key, 'before' => $before, 'after' => $data['state'], 'note' => $data['note']]);

        return $this->trainer($trainer, app(FeatureEvaluator::class));
    }

    public function features()
    {
        return Feature::orderBy('category')->orderBy('key')->get();
    }

    public function globalFeature(Request $request, Feature $feature)
    {
        $data = $request->validate(['global_enabled' => 'required|boolean', 'reason' => 'required|string|max:255']);
        $feature->update(['global_enabled' => $data['global_enabled']]);
        Access::audit($request->user(), 'feature.global', $feature, $data);

        return $feature;
    }

    public function plans()
    {
        $enabled = PlanFeature::where('enabled', true)->get()->groupBy('plan_id');

        return PlatformPlan::orderBy('price_minor')->get()->map(fn ($p) => $p->toArray() + ['feature_ids' => $enabled->get($p->id)?->pluck('feature_id') ?? []]);
    }

    public function savePlan(Request $request, ?PlatformPlan $plan = null)
    {
        $data = $request->validate([
            'name' => 'required|string|max:60', 'billing_interval' => 'required|in:monthly,yearly', 'currency' => 'required|string|size:3',
            'price_minor' => 'required|integer|min:0', 'onboarding_fee_minor' => 'required|integer|min:0',
            'commission_bps' => 'required|integer|between:0,10000', 'client_limit' => 'nullable|integer|min:1',
            'grace_days' => 'required|integer|between:0,90', 'is_active' => 'boolean', 'feature_ids' => 'array', 'feature_ids.*' => 'exists:features,id',
        ]);
        // Issued subscriptions keep their own snapshot of terms, so editing a plan never rewrites invoices.
        $plan = DB::transaction(function () use ($data, $plan) {
            $ids = $data['feature_ids'] ?? [];
            unset($data['feature_ids']);
            $plan = $plan ? tap($plan)->update($data) : PlatformPlan::create($data);
            foreach (Feature::pluck('id') as $featureId) {
                PlanFeature::updateOrCreate(['plan_id' => $plan->id, 'feature_id' => $featureId], ['enabled' => in_array($featureId, $ids)]);
            }

            return $plan;
        });
        Access::audit($request->user(), 'plan.saved', $plan, $data);

        return $plan;
    }

    public function invoices()
    {
        return PlatformInvoice::with('trainer:id,display_name')->orderByRaw("status = 'submitted' desc")->latest()->paginate(25);
    }

    public function proof(PlatformInvoice $invoice)
    {
        abort_unless($invoice->proof_path, 404);

        return Storage::disk('local')->response($invoice->proof_path);
    }

    public function reviewInvoice(Request $request, PlatformInvoice $invoice)
    {
        $data = $request->validate(['decision' => 'required|in:confirm,reject', 'note' => 'required_if:decision,reject|nullable|string|max:255']);
        if ($data['decision'] === 'confirm') {
            Billing::settlePlatformInvoice($invoice, $request->user());
        } else {
            $invoice = DB::transaction(function () use ($invoice, $data) {
                $invoice = PlatformInvoice::lockForUpdate()->findOrFail($invoice->id);
                abort_unless($invoice->status === 'submitted', 409, 'No payment proof is awaiting review.');
                $invoice->update(['status' => 'issued', 'review_note' => $data['note']]);

                return $invoice;
            });
            Access::audit($request->user(), 'platform_invoice.rejected', $invoice, $data);
            Access::notify($invoice->trainer->user_id, 'Your Nexis payment proof needs correction', '/trainer/billing', essential: true);
        }

        return $invoice->fresh();
    }

    public function catalog(Request $request, string $type)
    {
        $request->validate(['q' => 'nullable|string|max:100', 'category' => 'nullable|string|max:60']);
        $model = $type === 'foods' ? Food::class : Exercise::class;
        $owner = $type === 'foods' ? 'owner_user_id' : 'trainer_id';

        $page = $model::query()
            ->when($type === 'foods', fn ($query) => $query->where(fn ($w) => $w->whereNull('owner_user_id')
                ->orWhereIn('owner_user_id', User::where('role', 'trainer')->select('id'))), fn ($query) => $query->whereNull($owner))
            ->when($request->filled('q'), fn ($query) => $query->where('name', 'like', '%'.$request->string('q').'%'))
            ->when($request->filled('category'), fn ($query) => $query->where('category', $request->category))
            ->orderBy('name')->paginate(100);
        if ($type === 'foods') {
            $owners = User::whereIn('id', $page->getCollection()->pluck('owner_user_id')->filter()->unique())->pluck('name', 'id');
            $page->getCollection()->transform(function (Food $food) use ($owners) {
                $food->setAttribute('created_by', $food->owner_user_id ? ($owners[$food->owner_user_id] ?? 'Trainer') : null);

                return $food;
            });
        }

        return $page;
    }

    public function saveCatalog(Request $request, string $type, ?string $id = null)
    {
        [$model, $owner, $rules] = $type === 'foods'
            ? [Food::class, 'owner_user_id', CatalogRules::food()]
            : [Exercise::class, 'trainer_id', CatalogRules::exercise()];
        $data = $request->validate($rules + ['status' => 'required|in:draft,published,archived']
            + ($type === 'foods' ? ['share' => 'sometimes|boolean'] : []));
        $share = $type === 'foods' && $request->boolean('share');
        unset($data['share']);
        $item = $id
            ? ($type === 'foods'
                ? Food::where(fn ($q) => $q->whereNull('owner_user_id')->orWhereIn('owner_user_id', User::where('role', 'trainer')->select('id')))->findOrFail($id)
                : $model::whereNull($owner)->findOrFail($id))
            : new $model;
        $item->fill($data);
        if ($share) {
            $item->owner_user_id = null;
        }
        $item->save();
        Access::audit($request->user(), "catalog.$type.saved", $item);

        return $item;
    }

    public function audit()
    {
        return AuditEvent::leftJoin('users', 'users.id', '=', 'audit_events.actor_id')
            ->select('audit_events.*', 'users.name as actor')->orderByDesc('audit_events.created_at')->paginate(50);
    }
}
