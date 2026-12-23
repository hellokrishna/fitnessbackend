<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Points;
use App\Models\PlatformInvoice;
use App\Models\TrainerProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** A trainer's own points, their invitations to other trainers, and the points they give their clients. */
class RewardController extends Controller
{
    // All of this works before the account is operational, so a new trainer can enter a code and use points.

    public function show(Request $request)
    {
        $t = Access::trainer($request->user(), false);

        return [
            'balance' => Points::balance($t->id),
            'history' => Points::history($t->id),
            'invite_url' => config('nexis.frontend_url').'/signup?role=trainer&ref='.Points::trainerCode($t),
            'invited' => TrainerProfile::where('referred_by_trainer', $t->id)->count(),
            'referral_points' => config('nexis.points.trainer_referral'),
            'welcome_points' => config('nexis.points.trainer_welcome'),
            'value_minor' => config('nexis.points.value_minor'),
            'max_percent' => config('nexis.points.max_percent'),
            'can_enter_code' => ! $t->referred_by_trainer && ! PlatformInvoice::where('trainer_id', $t->id)->where('status', 'paid')->exists(),
            'client_rules' => $t->only(['rewards_on', 'points_workout', 'points_referral', 'points_purchase']),
        ];
    }

    public function saveRules(Request $request)
    {
        $t = Access::trainer($request->user());
        $t->forceFill($request->validate([
            'rewards_on' => 'required|boolean', 'points_workout' => 'required|integer|between:0,1000',
            'points_referral' => 'required|integer|between:0,10000', 'points_purchase' => 'required|integer|between:0,10000',
        ]))->save();
        Access::audit($request->user(), 'rewards.rules', $t);

        return $this->show($request);
    }

    public function enterCode(Request $request)
    {
        $t = Access::trainer($request->user(), false);
        $code = $request->validate(['code' => 'required|string|max:20'])['code'];
        abort_unless(Points::linkTrainer($t, $code), 422, 'That invitation code cannot be used on this account.');

        return $this->show($request);
    }

    public function usePoints(Request $request, string $id)
    {
        $t = Access::trainer($request->user(), false);

        return DB::transaction(function () use ($t, $id) {
            TrainerProfile::whereKey($t->id)->lockForUpdate()->first(); // points cannot be spent twice
            $invoice = PlatformInvoice::where('trainer_id', $t->id)->lockForUpdate()->findOrFail($id);
            abort_unless($invoice->status === 'issued', 409, 'This invoice is not awaiting payment.');
            abort_if($invoice->points_used > 0, 409, 'Points are already applied to this invoice.');
            $points = Points::usable(Points::balance($t->id), $invoice->amount_minor);
            abort_if($points === 0, 422, 'You have no points to use.');
            Points::hold($t->id, $invoice->id, $points);
            $invoice->update(['points_used' => $points, 'amount_minor' => $invoice->amount_minor - Points::worth($points)]);

            return $invoice;
        });
    }
}
