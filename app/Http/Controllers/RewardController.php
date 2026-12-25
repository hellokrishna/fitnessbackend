<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Account\Legal;
use App\Domain\Points;
use App\Models\PlatformInvoice;
use App\Models\TrainerProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** A trainer's own points, their invitations to other trainers, and the points they give their clients. */
class RewardController extends Controller
{
    private const INVITES_PER_DAY = 20;

    // All of this works before the account is operational, so a new trainer can enter a code and use points.

    public function show(Request $request)
    {
        $t = Access::trainer($request->user(), false);
        Points::settleInvites($t);
        $rules = Points::rules();

        return [
            ...Points::wallet($t->id),
            'invite_url' => config('nexis.frontend_url').'/signup?ref='.Points::trainerCode($t),
            'invited' => Points::invitedCount($t),
            'referral_points' => $rules['trainer_referral'],
            'trainee_points' => $rules['trainer_trainee'],
            'welcome_points' => $rules['trainer_welcome'],
            'value_minor' => $rules['value_minor'],
            'max_percent' => $rules['max_percent'],
            'email_ready' => GrowthController::canEmail(),
            'can_enter_code' => ! $t->referred_by_trainer && ! PlatformInvoice::where('trainer_id', $t->id)->where('status', 'paid')->exists(),
            'client_rules' => ['rewards_on' => (bool) $t->rewards_on, 'points_workout' => $rules['workout'],
                'points_referral' => $rules['referral'], 'points_purchase' => $rules['purchase']],
        ];
    }

    public function saveRules(Request $request)
    {
        $t = Access::trainer($request->user());
        // The trainer only opts in; how many points each action gets is the Super Admin's choice.
        $t->forceFill($request->validate(['rewards_on' => 'required|boolean']))->save();
        Access::audit($request->user(), 'rewards.rules', $t);

        return $this->show($request);
    }

    /** Emails another trainer the sign-up link that carries this trainer's code. */
    public function invite(Request $request)
    {
        $user = $request->user();
        $t = Access::trainer($user, false);
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }
        $email = $request->validate(['email' => 'required|email|max:190'])['email'];
        abort_if($email === $user->email, 422, 'Enter the email of the person you are inviting.');
        abort_unless($user->email_verified_at, 403, 'Verify your own email address first, then send invitations.');
        abort_unless(GrowthController::canEmail(), 503, 'No email provider is configured, so email cannot be sent.');
        abort_unless(RateLimiter::attempt("trainer-invites:{$user->id}", self::INVITES_PER_DAY, fn () => true, 86400), 429,
            'You can invite up to '.self::INVITES_PER_DAY.' trainers a day. Try again tomorrow.');

        // Same message whether or not the address has an account, so this cannot be used to find out.
        $code = Points::trainerCode($t);
        $link = config('nexis.frontend_url')."/signup?ref=$code&email=".urlencode($email);
        $welcome = Points::rule('trainer_welcome');
        $bonus = $welcome > 0 ? "\n\nIf you join as a trainer, you get $welcome welcome points after you verify your email." : '';
        try {
            Mail::raw("{$t->display_name} invited you to Nexis. You can join as a trainer or as a trainee.\n\nCreate your account here:\n$link$bonus"
                ."\n\nAlready have a trainer account? Sign in and enter the code $code on Invite & rewards."
                ."\n\nIf you were not expecting this, you can ignore it.",
                fn ($m) => $m->to($email)->replyTo($user->email, $t->display_name)->subject("{$t->display_name} invited you to Nexis"));
        } catch (\Throwable $e) {
            report($e);
            abort(502, 'The email could not be sent. Try again, or copy the link and send it yourself.');
        }
        Access::audit($user, 'trainer.invited', $t);

        return ['sent' => $email];
    }

    // ---- Super Admin ----

    public function rules()
    {
        return Points::rules();
    }

    public function savePlatformRules(Request $request)
    {
        $data = $request->validate([
            'workout' => 'required|integer|between:0,1000',
            'purchase' => 'required|integer|between:0,10000',
            'referral' => 'required|integer|between:0,10000',
            'trainer_referral' => 'required|integer|between:0,100000',
            'trainer_welcome' => 'required|integer|between:0,100000',
            'trainer_trainee' => 'required|integer|between:0,100000',
            'value_minor' => 'required|integer|between:1,100000',
            'max_percent' => 'required|integer|between:0,90',
        ]);
        DB::transaction(fn () => collect($data)->each(fn ($value, $name) => Legal::put("points.$name", (string) $value)));
        Access::audit($request->user(), 'platform.reward_rules_updated', null, $data);

        return Points::rules();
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
