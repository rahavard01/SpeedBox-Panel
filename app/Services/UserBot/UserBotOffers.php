<?php

namespace App\Services\UserBot;

use App\Models\{UserBotOffer, UserBotOrder, UserBotPlan, UserBotSession, UserBotSetting};
use App\Services\Growth\FirstPurchase;
use App\Services\SubscriptionServiceType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class UserBotOffers
{
    public static function festivalTitle(string $title): string
    {
        return preg_match('/^جشنواره(?:\s|ٔ|‌|$)/u', $title) ? $title : 'جشنوارهٔ '.$title;
    }

    public static function discount(array $payload): ?array
    {
        $first = isset($payload['first_purchase']['percent']);
        $title = $first ? FirstPurchase::TITLE : trim((string) ($payload['offer_title'] ?? ''));
        if ($title === '') return null;

        $percent = (int) ($first ? $payload['first_purchase']['percent'] : ($payload['offer_percent'] ?? 0));
        return [
            'first' => $first,
            'title' => $first ? $title : self::festivalTitle($title),
            'percent' => $percent > 0 ? \App\Support\JalaliDateFormatter::persianDigits((string) $percent).'٪' : '',
        ];
    }

    public function plans(UserBotSetting $setting): Collection
    {
        return UserBotPlan::orderedForSetting($setting->id)->filter(
            fn (UserBotPlan $plan) => $this->eligible($setting, $plan)
        )->values();
    }

    public function catalog(UserBotSetting $setting): Collection
    {
        $plans = $this->plans($setting);
        $services = [];
        $keys = $plans->map(fn ($plan) => UserBotPlan::normalizedKey($plan->plan_key))->unique();
        foreach (DB::table('panel_plan as pp')
            ->join('panel_tariff_groups as g', 'g.id', '=', 'pp.tariff_group_id')
            ->join('v2_plan as p', 'p.id', '=', 'pp.v2_plan_id')
            ->where('pp.enable', 1)->where('g.enable', 1)->whereIn('pp.plan_key', $keys)
            ->get(['g.id', 'g.group_type', 'g.is_default', 'pp.plan_key', 'p.service_type']) as $row) {
            $label = SubscriptionServiceType::label(SubscriptionServiceType::of($row));
            $services[$row->id.'_'.$row->plan_key] = $label;
            if ($row->is_default && $row->group_type === ($row->plan_key === 'volume_gig' ? 'volume' : 'time')) {
                $services[$row->plan_key] = $label;
            }
        }

        return $plans->map(fn (UserBotPlan $plan) => [
            'key' => $plan->plan_key,
            'service' => $services[$plan->plan_key] ?? null,
            'title' => $plan->title,
            'group' => UserBotPlanGroups::displayName($plan->group_name ?? ''),
            'price' => $plan->price,
            'per_gb' => str_ends_with($plan->plan_key, 'volume_gig'),
        ]);
    }

    public function eligible(UserBotSetting $setting, UserBotPlan $plan): bool
    {
        return $plan->is_enabled && $plan->price > 0
            && !in_array(UserBotPlan::normalizedKey($plan->plan_key), ['test', 'traffic_gig', 'gig'], true)
            && !str_contains($plan->title, 'تست')
            && UserBotPlan::availableTo($setting, $plan->plan_key);
    }

    public function orders(int $offerId): Builder
    {
        return UserBotOrder::query()->where('offer_id', $offerId)->where(function (Builder $orders) {
            $orders->whereIn('status', ['done', 'pending', 'card_processing', 'card_retry_pending',
                'crypto_pending', 'crypto_checking', 'crypto_retry_pending'])
                ->orWhere(function (Builder $waiting) {
                    $waiting->where('status', 'card_waiting_payment')->where(function (Builder $withinDeadline) {
                        $withinDeadline->whereNull('offer_receipt_deadline')
                            ->orWhere('offer_receipt_deadline', '>', now());
                    });
                });
        });
    }

    public function statistics(UserBotOffer $offer): array
    {
        $live = $this->orders($offer->id)
            ->selectRaw("COUNT(*) AS total, SUM(CASE WHEN status = 'done' OR payment_confirmed_at IS NOT NULL THEN 1 ELSE 0 END) AS sold")
            ->first();
        $sold = (int) $live->sold;
        $pending = (int) $live->total - $sold;
        return [
            'sold' => $sold,
            'pending' => $pending,
            'remaining' => max(0, $offer->capacity - $sold - $pending),
        ];
    }

    public function state(UserBotOffer $offer, array $counts): string
    {
        return match (true) {
            $offer->mode === 'draft' => 'draft',
            $offer->ends_at->lte(now()) => 'expired',
            $offer->mode === 'paused' => 'paused',
            $offer->starts_at->gt(now()) => 'scheduled',
            $counts['remaining'] === 0 => 'sold_out',
            default => 'active',
        };
    }

    public function quote(
        UserBotSetting $setting, UserBotSession $session, string $key, int $units, ?string $code = null,
        ?string $orderType = null
    ): ?array {
        $first = $orderType === 'buy_account' ? FirstPurchase::eligible($setting, $session) : null;
        return $this->price($setting, $session, $key, $units, $code, $first);
    }

    public function keyboardPlans(UserBotSetting $setting, UserBotSession $session, Collection $plans): array
    {
        $first = $session->state === 'buy_select_group' ? FirstPurchase::eligible($setting, $session) : null;
        return $plans->map(function (array $plan) use ($setting, $session, $first) {
            $quote = $this->price($setting, $session, $plan['plan_key'], 1, null, $first);
            return $plan + ['discount_percent' => $quote['percent'] ?? null, 'has_offer' => !empty($quote['id'])];
        })->all();
    }

    private function price(
        UserBotSetting $setting, UserBotSession $session, string $key, int $units, ?string $code, ?array $first
    ): ?array {
        $plan = UserBotPlan::query()->where('setting_id', $setting->id)->where('plan_key', $key)->first();
        if (!$plan || !$this->eligible($setting, $plan)) {
            return null;
        }

        $base = $plan->price * $units;
        $quote = ['base' => $base, 'amount' => $base, 'id' => null, 'title' => null,
            'remaining' => null, 'has_code' => false, 'matched_code' => false, 'uses_code' => false,
            'code_error' => $code === null ? null : 'invalid'];
        $offers = UserBotOffer::query()->listed()->where('setting_id', $setting->id)->where('mode', 'active')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())->orderBy('id')->get();

        $bestCodeAmount = $base;
        foreach ($offers as $offer) {
            $matchesCode = $code !== null && $offer->code === $code;
            if ($matchesCode) {
                $quote['code_error'] = 'unavailable';
            }
            if ($offer->scope !== 'all' && !in_array($key, $offer->plan_keys, true)) {
                continue;
            }
            $amount = (int) round($base * (100 - $offer->percent) / 100);
            if ($amount <= 0 || $amount >= $base) {
                continue;
            }
            $live = $this->orders($offer->id);
            $remaining = $offer->capacity - (clone $live)->count();
            if ($remaining <= 0) {
                if ($matchesCode) {
                    $quote['code_error'] = 'sold_out';
                }
                continue;
            }
            if ($offer->buyer_limit !== null && $live->where('session_id', $session->id)->count() >= $offer->buyer_limit) {
                if ($matchesCode) {
                    $quote['code_error'] = 'buyer_limit';
                }
                continue;
            }
            if ($offer->code !== null) {
                $bestCodeAmount = min($bestCodeAmount, $amount);
                if (!$matchesCode) {
                    continue;
                }
                $quote['matched_code'] = true;
                $quote['code_error'] = null;
            }

            // With equal prices, keep an automatic offer ahead of a code-only offer.
            if ($amount < $quote['amount']
                || ($amount === $quote['amount'] && $offer->code === null && !empty($quote['uses_code']))) {
                $quote = array_replace($quote, ['amount' => $amount, 'id' => $offer->id, 'title' => $offer->title,
                    'percent' => (int) $offer->percent, 'remaining' => $remaining, 'uses_code' => $offer->code !== null]);
            }
        }
        if ($quote['code_error'] === 'invalid' && UserBotOffer::query()->listed()
            ->where('setting_id', $setting->id)->where('code', $code)->exists()) {
            $quote['code_error'] = 'unavailable';
        }
        if ($first && FirstPurchase::applies($first, $key)) {
            $amount = (int) round($base * (100 - $first['percent']) / 100);
            if ($amount > 0 && $amount < $base && $amount <= $quote['amount']) {
                $quote = array_replace($quote, ['amount' => $amount, 'id' => null, 'remaining' => null,
                    'title' => FirstPurchase::TITLE, 'uses_code' => false, 'first_campaign_id' => $first['id'],
                    'percent' => $first['percent']]);
            }
        }
        $quote['has_code'] = $bestCodeAmount < $quote['amount'];
        return $quote;
    }

    /** Call inside the same transaction as order creation, before deriving payable amounts. */
    public function confirm(UserBotSetting $setting, UserBotSession $session, array $data, array $payload = []): array
    {
        if (!in_array($data['order_type'] ?? '', ['buy_account', 'renew_account'], true)
            || !array_key_exists('offer_quote', $data)) {
            return ['payload' => $payload];
        }

        $setting = UserBotSetting::query()->whereKey($setting->id)->lockForUpdate()->firstOrFail();
        $quote = $this->quote($setting, $session, $data['selected_plan']['plan_key'],
            max(1, (int) ($data['traffic_gb'] ?? 1)), $data['offer_code'] ?? null, $data['order_type']);
        if (!$quote || $quote['amount'] !== (int) $data['amount']
            || ($quote['first_campaign_id'] ?? null) !== ($data['offer_quote']['first_campaign_id'] ?? null)
            || (isset($quote['first_campaign_id']) && ($quote['base'] !== ($data['offer_quote']['base'] ?? null)
                || $quote['percent'] !== ($data['offer_quote']['percent'] ?? null)))
            || $quote['id'] !== ($data['offer_quote']['id'] ?? null)) {
            throw new UserBotOfferChanged();
        }

        if (isset($quote['first_campaign_id'])) {
            return ['first_campaign_id' => $quote['first_campaign_id'], 'first_base_amount' => $quote['base'],
                'payload' => $payload + ['first_purchase' => [
                    'campaign_id' => $quote['first_campaign_id'], 'percent' => $quote['percent'],
                    'base' => $quote['base'], 'discount' => $quote['base'] - $quote['amount'], 'amount' => $quote['amount'],
                ]]];
        }
        if ($quote['id'] === null) {
            return ['payload' => $payload];
        }

        return ['offer_id' => $quote['id'], 'payload' => $payload + [
            'offer_title' => $quote['title'], 'offer_percent' => $quote['percent'],
        ]];
    }
}
