<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\FitnessPlans;
use App\Domain\PersonalTraining;
use App\Models\ClientProfile;
use App\Models\FitnessPlanListing;
use App\Models\FitnessPlanPurchase;
use App\Models\Food;
use App\Models\PlatformSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FitnessPlanController extends Controller
{
    private function setting(string $key): ?string
    {
        return PlatformSetting::where('key', "fitness_plans.$key")->value('value');
    }

    private function payment(): array
    {
        return ['instructions' => $this->setting('instructions'), 'has_qr' => (bool) $this->setting('qr_path')];
    }

    private function published()
    {
        return FitnessPlanListing::where('status', 'published')->where(fn ($q) => $q->whereNull('trainer_id')->orWhereHas('trainer', fn ($t) => $t->where('review_state', 'approved')->whereHas('user', fn ($u) => $u->where('status', 'active'))));
    }

    private function seller(FitnessPlanListing $plan): string
    {
        return $plan->trainer?->user?->name ?? 'Nexis';
    }

    public function catalog(Request $request)
    {
        $client = Access::client($request->user());
        $filter = $request->validate(['q' => 'nullable|string|max:100', 'kind' => 'nullable|in:workout,meal,combined', 'seller' => 'nullable|in:nexis,trainer']);
        $plans = $this->published()->with('trainer.user:id,name,status')
            ->when($filter['q'] ?? null, fn ($q, $term) => $q->where('title', 'like', "%$term%"))
            ->when($filter['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->when($filter['seller'] ?? null, fn ($q, $seller) => $seller === 'nexis' ? $q->whereNull('trainer_id') : $q->whereNotNull('trainer_id'))
            ->orderBy('price_minor')->latest()->paginate(24);
        // Do not expose the paid content or the trainer profile to prospective purchasers.
        $plans->through(fn ($p) => $p->only(['id', 'title', 'description', 'level', 'kind', 'price_minor', 'workout_days', 'meal_days']) + ['seller' => $this->seller($p)]);

        return ['plans' => $plans, 'payment' => $this->payment(), 'mine' => FitnessPlanPurchase::where('client_id', $client->id)->with('runs')->latest()->get()];
    }

    public function library(Request $request)
    {
        $client = null;
        if ($request->user()->role === 'client') {
            $client = Access::client($request->user());
        } elseif ($request->user()->role === 'trainer') {
            Access::trainer($request->user());
        }
        $q = $request->validate(['q' => 'nullable|string|max:100', 'type' => 'required|in:exercise,food']);
        $term = $q['q'] ?? '';
        $query = $q['type'] === 'exercise' ? PersonalTraining::catalog() : Food::where('status', 'published')->where(fn ($w) => $w->whereNull('owner_user_id')->when(isset($client), fn ($w) => $w->orWhere('owner_user_id', $client->user_id)));

        return $query->where('name', 'like', "%$term%")->orderBy('name')->limit(40)->get();
    }

    public function buy(Request $request, string $id)
    {
        $client = Access::client($request->user());
        $data = $request->validate([
            'expected_price_minor' => 'required|integer|min:0',
            'paid_on' => 'nullable|date|before_or_equal:tomorrow',
            'reference' => 'nullable|string|max:100',
            'proof' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
            'accept' => 'accepted',
        ]);
        $purchase = DB::transaction(function () use ($request, $client, $id, $data) {
            ClientProfile::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $existing = FitnessPlanPurchase::where('client_id', $client->id)->where('listing_id', $id)->lockForUpdate()->first();
            if ($existing && $existing->status !== 'rejected') {
                return $existing;
            }
            $plan = $this->published()->lockForUpdate()->findOrFail($id);
            abort_unless($plan->price_minor === (int) $data['expected_price_minor'], 409, 'The price changed. Refresh the store before paying.');
            if ($plan->price_minor > 0) {
                abort_unless($this->setting('instructions') || $this->setting('qr_path'), 409, 'Payments are not configured yet.');
                abort_unless($request->hasFile('proof') && ! empty($data['paid_on']), 422, 'Upload payment proof and the payment date.');
                $proof = $request->file('proof')->store('proofs/fitness-plans', 'local');
                abort_unless($proof, 500, 'Could not save payment proof.');
            }
            $values = [
                'title' => $plan->title, 'amount_minor' => $plan->price_minor, 'status' => $plan->price_minor ? 'submitted' : 'owned',
                'original' => $plan->content, 'content' => $plan->content, 'reference' => $data['reference'] ?? null,
                'paid_on' => $plan->price_minor ? $data['paid_on'] : null, 'proof_path' => $proof ?? null,
                'review_note' => null, 'reviewed_at' => null, 'reviewed_by' => null,
            ];
            if ($existing) {
                $oldProof = $existing->proof_path;
                $existing->update($values);
                if ($oldProof) {
                    DB::afterCommit(fn () => Storage::disk('local')->delete($oldProof));
                }
                $purchase = $existing;
            } else {
                $purchase = FitnessPlanPurchase::create(['listing_id' => $id, 'client_id' => $client->id] + $values);
            }
            Access::audit($request->user(), 'fitness_plan.purchase', $purchase, ['amount_minor' => $purchase->amount_minor]);
            if ($purchase->status === 'submitted') {
                Access::notifyAdmins('Fitness plan payment awaits review', '/admin/fitness-plans');
            }

            return $purchase;
        });

        return response()->json($purchase, 201);
    }

    private function owned(Request $request, string $id)
    {
        return FitnessPlanPurchase::where('client_id', Access::client($request->user())->id)->where('status', 'owned')->findOrFail($id);
    }

    public function detail(Request $request, string $id)
    {
        return $this->owned($request, $id)->load('runs')->makeVisible('content');
    }

    public function customize(Request $request, string $id)
    {
        $client = Access::client($request->user());
        $purchase = $this->owned($request, $id);
        $content = $request->boolean('restore') ? $purchase->original : FitnessPlans::prepare($request->all(), $client);
        $purchase->update(['content' => $content]);

        return $purchase->makeVisible('content');
    }

    public function activate(Request $request, string $id)
    {
        $date = $request->validate(['start_date' => 'required|date_format:Y-m-d'])['start_date'];

        return response()->json(FitnessPlans::activate(Access::client($request->user()), $id, $date), 201);
    }

    public function management(Request $request)
    {
        $admin = $request->user()->role === 'super_admin';
        $trainer = $admin ? null : Access::trainer($request->user());
        $listings = FitnessPlanListing::with('trainer.user:id,name,status')->when(! $admin, fn ($q) => $q->where('trainer_id', $trainer->id))->latest()->paginate(30);
        $listings->through(fn ($p) => $p->only(['id', 'title', 'description', 'level', 'kind', 'price_minor', 'workout_days', 'meal_days', 'status', 'review_note']) + ['seller' => $this->seller($p)]);
        $sales = FitnessPlanPurchase::query()->with('client.user:id,name,email')->when(! $admin, fn ($q) => $q->whereHas('listing', fn ($q) => $q->where('trainer_id', $trainer->id))->where('status', 'owned'))->latest()->paginate(30, ['*'], 'sales_page');
        $sales->through(fn ($p) => $p->only(['id', 'listing_id', 'title', 'amount_minor', 'status', 'paid_on', 'reference', 'review_note', 'created_at']) + ($admin ? ['buyer' => $p->client?->user?->name, 'has_proof' => (bool) $p->proof_path] : []));

        return ['listings' => $listings, 'sales' => $sales, 'payment' => $admin ? $this->payment() : null];
    }

    private function managed(Request $request, string $id)
    {
        $query = FitnessPlanListing::query();
        if ($request->user()->role !== 'super_admin') {
            $query->where('trainer_id', Access::trainer($request->user())->id);
        }

        return $query->findOrFail($id);
    }

    public function manageDetail(Request $request, string $id)
    {
        return $this->managed($request, $id)->makeVisible('content');
    }

    public function save(Request $request, ?string $id = null)
    {
        $admin = $request->user()->role === 'super_admin';
        $trainer = $admin ? null : Access::trainer($request->user());
        $input = $request->validate(['title' => 'required|string|max:120', 'description' => 'required|string|max:2000', 'level' => 'required|in:beginner,intermediate,advanced,general', 'price_minor' => 'required|integer|between:0,100000000']);
        $content = FitnessPlans::prepare($request->all());
        $fields = $input + FitnessPlans::summary($content) + ['content' => $content, 'status' => $admin ? 'published' : 'pending', 'review_note' => null];
        if ($id) {
            $plan = $this->managed($request, $id);
            $plan->update($fields);
        } else {
            $plan = FitnessPlanListing::create(['trainer_id' => $trainer?->id] + $fields);
        }
        Access::audit($request->user(), 'fitness_plan.save', $plan);
        if (! $admin) {
            Access::notifyAdmins('Trainer fitness plan submitted for approval', '/admin/fitness-plans');
        }

        return response()->json($plan, $id ? 200 : 201);
    }

    public function listingAction(Request $request, string $id)
    {
        $admin = $request->user()->role === 'super_admin';
        $data = $request->validate(['status' => 'required|in:published,rejected,archived', 'note' => 'required_if:status,rejected|nullable|string|max:500']);
        abort_if(! $admin && $data['status'] !== 'archived', 403);
        $plan = $this->managed($request, $id);
        $plan->update(['status' => $data['status'], 'review_note' => $data['note'] ?? null]);
        Access::audit($request->user(), 'fitness_plan.status', $plan, ['status' => $plan->status]);

        return $plan;
    }

    public function review(Request $request, string $id)
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'note' => 'required_if:decision,reject|nullable|string|max:500']);

        return DB::transaction(function () use ($request, $id, $data) {
            $purchase = FitnessPlanPurchase::lockForUpdate()->findOrFail($id);
            abort_unless($purchase->status === 'submitted', 409, 'This payment has already been reviewed.');
            $purchase->update(['status' => $data['decision'] === 'approve' ? 'owned' : 'rejected', 'review_note' => $data['note'] ?? null, 'reviewed_at' => now(), 'reviewed_by' => $request->user()->id]);
            Access::audit($request->user(), 'fitness_plan.payment_review', $purchase, ['status' => $purchase->status]);
            Access::notify($purchase->client->user_id, $purchase->status === 'owned' ? 'Your fitness plan is ready' : 'Fitness plan payment needs attention', '/client/fitness-plans');

            return $purchase;
        });
    }

    public function proof(string $id)
    {
        $proof = FitnessPlanPurchase::findOrFail($id)->proof_path;
        abort_unless($proof, 404);

        return Storage::disk('local')->response($proof);
    }

    public function settings(Request $request)
    {
        $data = $request->validate(['instructions' => 'nullable|string|max:3000', 'qr' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:2048']);
        PlatformSetting::updateOrCreate(['key' => 'fitness_plans.instructions'], ['value' => $data['instructions'] ?? null]);
        if ($request->hasFile('qr')) {
            PlatformSetting::updateOrCreate(['key' => 'fitness_plans.qr_path'], ['value' => $request->file('qr')->store('qr', 'local')]);
        }

        return $this->payment();
    }

    public function qr(Request $request)
    {
        $path = $this->setting('qr_path');
        abort_unless($path, 404);

        return $request->boolean('download') ? Storage::disk('local')->download($path, 'nexis-plan-payment.'.pathinfo($path, PATHINFO_EXTENSION)) : Storage::disk('local')->response($path);
    }
}
