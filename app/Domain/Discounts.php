<?php

namespace App\Domain;

use App\Models\ClientInvoice;
use App\Models\Package;
use App\Models\PromoCode;
use App\Models\Relationship;
use Illuminate\Support\Str;

/** One discount per invoice, the best one: a promo code or a referral reward. Callers hold a transaction. */
class Discounts
{
    /** @param  ?string  $ignoreInvoice  the open invoice being repriced, so it does not count against itself */
    public static function for(Relationship $rel, Package $package, ?string $code = null, ?string $ignoreInvoice = null): array
    {
        $mine = fn () => ClientInvoice::where('relationship_id', $rel->id)->where('status', '!=', 'void')
            ->when($ignoreInvoice, fn ($q) => $q->whereKeyNot($ignoreInvoice));
        $best = ['percent' => 0];
        $percent = (int) $rel->trainer->referral_percent;

        // A referred friend saves on the first package.
        if ($percent && $rel->referred_by && ! $mine()->exists()) {
            $best = ['percent' => $percent, 'discount_source' => 'referral_friend'];
        }
        // Whoever referred them saves once for every friend who has paid.
        if ($percent) {
            $earned = Relationship::where('referred_by', $rel->id)
                ->whereIn('id', ClientInvoice::whereIn('status', ['paid', 'part_refunded'])->select('relationship_id'))->count();
            if ($earned > $mine()->where('terms->discount_source', 'referral_reward')->count() && $percent > $best['percent']) {
                $best = ['percent' => $percent, 'discount_source' => 'referral_reward'];
            }
        }

        if ($code !== null && $code !== '') {
            $promo = PromoCode::where('trainer_id', $rel->trainer_id)->where('code', Str::upper(trim($code)))->lockForUpdate()->first();
            // A code already on the invoice being repriced stays, even if it has since expired or been switched off.
            $kept = $promo && $ignoreInvoice && (ClientInvoice::find($ignoreInvoice)?->terms['promo_id'] ?? null) === $promo->id;
            if (! $kept) {
                // The expiry date means the end of that day where the trainer is.
                abort_unless($promo && $promo->is_active && (! $promo->expires_on || $promo->expires_on->toDateString() >= now($rel->trainer->timezone ?: config('app.timezone'))->toDateString())
                    && (! $promo->package_id || $promo->package_id === $package->id), 422, 'That promo code is not valid for this package.');
                abort_if($mine()->where('terms->promo_id', $promo->id)->exists(), 422, 'You have already used that promo code.');
                abort_if($promo->max_uses && self::uses($promo, $ignoreInvoice) >= $promo->max_uses, 422, 'That promo code has been fully used.');
            }
            if ($promo->percent >= $best['percent']) {
                $best = ['percent' => $promo->percent, 'discount_source' => 'promo', 'promo_id' => $promo->id, 'promo_code' => $promo->code];
            }
        }

        $off = intdiv($package->price_minor * $best['percent'], 100);
        unset($best['percent']);

        return ['discount_minor' => $off, 'amount_minor' => $package->price_minor - $off, 'terms' => $off ? $best + ['discount_minor' => $off] : []];
    }

    public static function uses(PromoCode $promo, ?string $ignoreInvoice = null): int
    {
        return ClientInvoice::where('terms->promo_id', $promo->id)->where('status', '!=', 'void')
            ->when($ignoreInvoice, fn ($q) => $q->whereKeyNot($ignoreInvoice))->count();
    }
}
