<?php

namespace App\Services\UserBot;

use App\Models\{UserBotOffer, UserBotOrder, UserBotPlan, UserBotSession, UserBotSetting};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class UserBotOffers
{
    public function plans(UserBotSetting $setting): Collection
    {
        return UserBotPlan::orderedForSetting($setting->id)->filter(
            fn (UserBotPlan $plan) => $this->eligible($setting, $plan)
        )->values();
    }

    private function eligible(UserBotSetting $setting, UserBotPlan $plan): bool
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
        UserBotSetting $setting, UserBotSession $session, string $key, int $units, ?string $code = null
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
                $quote['has_code'] = true;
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
                    'remaining' => $remaining, 'uses_code' => $offer->code !== null]);
            }
        }
        if ($quote['code_error'] === 'invalid' && UserBotOffer::query()->listed()
            ->where('setting_id', $setting->id)->where('code', $code)->exists()) {
            $quote['code_error'] = 'unavailable';
        }
        return $quote;
    }

    /** Call inside the same transaction as order creation, before deriving payable amounts. */
    public function confirm(UserBotSetting $setting, UserBotSession $session, array $data, array $payload = []): array
    {
        if (!in_array($data['order_type'] ?? '', ['buy_account', 'renew_account'], true)
            || !array_key_exists('offer_quote', $data)) {
            return ['payload' => $payload];
        }

        UserBotSetting::query()->whereKey($setting->id)->lockForUpdate()->firstOrFail();
        $quote = $this->quote($setting, $session, $data['selected_plan']['plan_key'],
            max(1, (int) ($data['traffic_gb'] ?? 1)), $data['offer_code'] ?? null);
        if (!$quote || $quote['amount'] !== (int) $data['amount']
            || $quote['id'] !== ($data['offer_quote']['id'] ?? null)) {
            throw new UserBotOfferChanged();
        }

        if ($quote['id'] === null) {
            return ['payload' => $payload];
        }

        return ['offer_id' => $quote['id'], 'payload' => $payload + ['offer_title' => $quote['title']]];
    }
}
