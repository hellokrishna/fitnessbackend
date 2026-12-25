<?php

namespace App\Http\Controllers;

use App\Domain\Access;
use App\Domain\Account\Notifier;
use App\Domain\Discounts;
use App\Domain\Points;
use App\Models\Invitation;
use App\Models\Package;
use App\Models\PromoCode;
use App\Models\Relationship;
use App\Models\TrainerProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** How trainers and clients bring people in: personal QR codes, referrals, promo codes and email invitations. */
class GrowthController extends Controller
{
    private const MAX_EMAILS = 20;

    private const MAX_FRIENDS = 10;

    private const FRIENDS_PER_DAY = 30;

    // ---- trainer ----

    public function qr(Request $request)
    {
        $t = Access::trainer($request->user());

        return [
            'url' => self::link($this->code($t, 'join_code')),
            'referral_percent' => (int) $t->referral_percent,
            'referred' => Relationship::where('trainer_id', $t->id)->whereNotNull('referred_by')->count(),
            'email_ready' => self::canEmail(),
        ];
    }

    /** The old printed code stops working at once. */
    public function resetQr(Request $request)
    {
        $t = Access::trainer($request->user());
        $t->forceFill(['join_code' => null])->save();
        Access::audit($request->user(), 'qr.reset', $t);

        return $this->qr($request);
    }

    public function referral(Request $request)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate(['percent' => 'required|integer|between:0,50']);
        $t->forceFill(['referral_percent' => $data['percent']])->save();

        return $this->qr($request);
    }

    public function emailInvites(Request $request)
    {
        $t = Access::trainer($request->user());
        $data = $request->validate(['emails' => 'required|string|max:3000', 'message' => 'nullable|string|max:500']);
        abort_unless(self::canEmail(), 503, 'No email provider is configured, so email cannot be sent.');
        $emails = collect(preg_split('/[\s,;]+/', Str::lower($data['emails']), -1, PREG_SPLIT_NO_EMPTY))->unique()->values();
        abort_if($emails->count() > self::MAX_EMAILS, 422, 'Send to at most '.self::MAX_EMAILS.' addresses at a time.');

        $sent = $failed = [];
        foreach ($emails as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $failed[] = $email;

                continue;
            }
            $token = Str::random(48);
            $invite = Invitation::create(['trainer_id' => $t->id, 'token_hash' => hash('sha256', $token), 'email' => $email,
                'reusable' => false, 'expires_at' => now()->addDays(config('nexis.invite_ttl_days'))]);
            $note = empty($data['message']) ? '' : $data['message']."\n\n";
            try {
                Mail::raw("{$note}{$t->display_name} invited you to train together on Nexis.\n\nJoin here: ".self::link($token)
                    ."\n\nThe link is for this email address only and works for ".config('nexis.invite_ttl_days').' days.',
                    fn ($m) => $m->to($email)->replyTo($request->user()->email, $t->display_name)->subject("{$t->display_name} invited you to Nexis"));
                $sent[] = $email;
                if ($invitee = User::where('email', $email)->where('role', 'client')->first()) {
                    Access::notify($invitee->id, "{$t->display_name} invited you to train", '/client/connection');
                }
            } catch (\Throwable $e) {
                report($e);
                $invite->delete();
                $failed[] = $email;
            }
        }
        Access::audit($request->user(), 'invitations.emailed', $t, ['sent' => count($sent)]);

        return ['sent' => $sent, 'failed' => $failed];
    }

    public function promoCodes(Request $request)
    {
        $t = Access::trainer($request->user());

        return PromoCode::where('trainer_id', $t->id)->latest()->get()->map(fn ($p) => $p->toArray() + ['uses' => Discounts::uses($p)]);
    }

    public function savePromoCode(Request $request, ?string $id = null)
    {
        $t = Access::trainer($request->user());
        if ($id) {
            $data = $request->validate(['is_active' => 'required|boolean']);

            return tap(PromoCode::where('trainer_id', $t->id)->findOrFail($id))->update($data);
        }
        if (is_string($request->input('code'))) {
            $request->merge(['code' => Str::upper(trim($request->input('code')))]);
        }
        $data = $request->validate([
            'code' => ['required', 'regex:/^[A-Z0-9]{3,20}$/', Rule::unique('promo_codes')->where('trainer_id', $t->id)],
            'percent' => 'required|integer|between:1,90',
            'package_id' => ['nullable', 'string', Rule::exists('packages', 'id')->where('trainer_id', $t->id)],
            'max_uses' => 'nullable|integer|between:1,100000',
            'expires_on' => 'nullable|date|after_or_equal:'.now($t->timezone ?: config('app.timezone'))->toDateString(),
        ], ['code.regex' => 'Use 3 to 20 letters and numbers.', 'code.unique' => 'You already have that code.']);

        return PromoCode::create($data + ['trainer_id' => $t->id]);
    }

    // ---- client ----

    public function referralLink(Request $request)
    {
        $client = Access::client($request->user());
        $rel = Relationship::with('trainer')->where('client_id', $client->id)->where('status', 'active')->first();
        // Without a trainer there is nobody to refer to, so friends are simply invited to sign up.
        if (! $rel) {
            return ['url' => self::signupLink(), 'trainer_name' => null, 'percent' => 0, 'joined' => 0, 'email_ready' => self::canEmail(), 'points' => Points::clientWallet(null)];
        }

        return [
            'email_ready' => self::canEmail(),
            'url' => self::link($this->code($rel, 'referral_code')),
            'trainer_name' => $rel->trainer->display_name,
            'percent' => (int) $rel->trainer->referral_percent,
            'joined' => Relationship::where('referred_by', $rel->id)->count(),
            'points' => Points::clientWallet($rel),
        ];
    }

    /** A client emails friends the joining link. Addresses are not kept, and nothing says whether one is registered. */
    public function emailFriends(Request $request)
    {
        $user = $request->user();
        $client = Access::client($user);
        $data = $request->validate([
            'emails' => 'required|array|min:1|max:'.self::MAX_FRIENDS, 'emails.*' => 'required|email|max:190',
            // No links in the note: this mail leaves from the platform's own address.
            'message' => ['nullable', 'string', 'max:300', 'not_regex:~://|www\.~i'],
        ], ['emails.*.email' => 'Check the email addresses.', 'message.not_regex' => 'Remove the web address from your note.']);
        abort_unless($user->email_verified_at, 403, 'Verify your own email address first, then invite friends.');
        abort_unless(self::canEmail(), 503, 'No email provider is configured, so email cannot be sent.');

        $emails = collect($data['emails'])->map(fn ($e) => Str::lower($e))->unique()->values();
        $key = "friend-invites:{$user->id}";
        abort_if(RateLimiter::remaining($key, self::FRIENDS_PER_DAY) < $emails->count(), 429,
            'You can invite up to '.self::FRIENDS_PER_DAY.' friends a day. Try again tomorrow.');

        $rel = Relationship::with('trainer')->where('client_id', $client->id)->where('status', 'active')->first();
        $link = $rel ? self::link($this->code($rel, 'referral_code')) : self::signupLink();
        $intro = $rel ? "{$user->name} invited you to train with {$rel->trainer->display_name} on Nexis." : "{$user->name} invited you to join Nexis.";
        $percent = (int) ($rel?->trainer->referral_percent ?? 0);
        $offer = $percent > 0 ? "\n\nJoin with this link to get {$percent}% off your first package." : '';
        $note = empty($data['message']) ? '' : "\n\n{$user->name} says: {$data['message']}";

        $sent = $failed = [];
        foreach ($emails as $email) {
            RateLimiter::hit($key, 86400);
            try {
                Mail::raw("{$intro}{$note}{$offer}\n\nJoin here: {$link}\n\nIf you were not expecting this, you can ignore it.",
                    fn ($m) => $m->to($email)->replyTo($user->email, $user->name)->subject("{$user->name} invited you to Nexis"));
                $sent[] = $email;
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $email;
            }
        }
        Access::audit($user, 'friends.invited', $client, ['sent' => count($sent)]);

        return ['sent' => $sent, 'failed' => $failed];
    }

    // ---- public ----

    /** Packages of an approved trainer on the public website. */
    public function publicPackages(TrainerProfile $trainer)
    {
        abort_unless($trainer->listed && $trainer->review_state === 'approved' && Access::operational($trainer), 404);

        return self::packagesOf($trainer);
    }

    public static function packagesOf(TrainerProfile $trainer)
    {
        return Package::where('trainer_id', $trainer->id)->where('is_active', true)->orderBy('price_minor')->get()
            ->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'description' => $p->description, 'price_minor' => $p->price_minor, 'currency' => $p->currency,
                'session_count' => $p->session_count, 'validity_days' => $p->validity_days, 'ai_food' => (bool) $p->ai_food,
                'program_id' => (bool) $p->program_id, 'meal_template_id' => (bool) $p->meal_template_id,
            ]);
    }

    public static function canEmail(): bool
    {
        // Locally the mail log stands in for a provider.
        return Notifier::mailConfigured() || app()->environment('local', 'testing');
    }

    private static function signupLink(): string
    {
        return config('nexis.frontend_url').'/signup?role=client';
    }

    private static function link(string $token): string
    {
        return config('nexis.frontend_url')."/invite/$token";
    }

    private function code(Model $owner, string $column): string
    {
        if (! $owner->{$column}) {
            $owner->forceFill([$column => Str::upper(Str::random(10))])->save();
        }

        return $owner->{$column};
    }
}
