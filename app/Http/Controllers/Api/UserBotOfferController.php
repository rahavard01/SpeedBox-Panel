<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{UserBotOffer, UserBotPlan, UserBotSetting};
use App\Services\UserBot\{UserBotOffers, UserBotPlanGroups};
use App\Services\SubscriptionServiceType;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\{Rule, ValidationException};

final class UserBotOfferController extends Controller
{
    public function access(Request $request)
    {
        $setting = $this->setting($request);
        $available = $setting?->campaignsAvailable() ?? false;

        return response()->json([
            'available' => $available,
            'active' => $available && $setting->is_enabled,
            'growth_preview' => \App\Services\Growth\Campaigns::preview($setting),
        ]);
    }

    public function index(Request $request, UserBotOffers $pricing)
    {
        $setting = $this->requireCampaignAccess($request);

        $plans = $pricing->plans($setting);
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

        return response()->json([
            'plans' => $plans->map(fn (UserBotPlan $plan) => [
                'key' => $plan->plan_key,
                'service' => $services[$plan->plan_key] ?? null,
                'title' => $plan->title,
                'group' => UserBotPlanGroups::displayName($plan->group_name ?? ''),
                'price' => $plan->price,
                'per_gb' => str_ends_with($plan->plan_key, 'volume_gig'),
            ]),
            'offers' => UserBotOffer::query()->listed()->where('setting_id', $setting->id)->latest('id')->get()
                ->map(fn (UserBotOffer $offer) => $this->serialize($offer, $pricing)),
        ]);
    }

    public function save(Request $request, UserBotOffers $pricing, ?int $offerId = null)
    {
        $setting = $this->requireCampaignAccess($request);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:65'],
            'kind' => ['sometimes', Rule::in(['percent'])],
            'activation' => ['required', Rule::in(['public', 'code'])],
            'percent' => ['required', 'integer', 'between:1,99'],
            'code' => ['required_if:activation,code', 'nullable', 'regex:/^[A-Za-z0-9_-]{3,24}$/D'],
            'scope' => ['required', Rule::in(['single', 'selected', 'all'])],
            'plan_keys' => ['present', 'array'],
            'plan_keys.*' => ['required', 'string', 'max:80', 'distinct'],
            'capacity' => ['required', 'integer', 'between:1,100000'],
            'buyer_limit' => ['nullable', 'integer', 'min:1', 'lte:capacity'],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['required', 'date_format:Y-m-d\TH:i', 'after:starts_at'],
        ]);

        $offer = DB::transaction(function () use ($setting, $pricing, $offerId, $data) {
            $this->lockCampaignAccess($setting);
            $offer = $offerId === null ? null : $this->findOffer($setting, $offerId);
            $plans = $pricing->plans($setting)->keyBy('plan_key');
            $keys = $data['scope'] === 'all' ? $plans->keys()->all() : $data['plan_keys'];
            if (!$keys || ($data['scope'] === 'single' && count($keys) !== 1)) {
                $message = $data['scope'] === 'all' ? 'تعرفهٔ فعالی برای خرید وجود ندارد.' : 'حداقل یک تعرفهٔ خرید را انتخاب کنید.';
                throw ValidationException::withMessages(['plan_keys' => $message]);
            }
            if (array_diff($keys, $plans->keys()->all())) {
                throw ValidationException::withMessages(['plan_keys' => 'بعضی از تعرفه‌های انتخاب‌شده دیگر برای خرید فعال نیستند.']);
            }

            $code = $data['activation'] === 'code' ? strtoupper($data['code']) : null;
            if ($code !== null && UserBotOffer::query()->listed()->where('setting_id', $setting->id)->where('code', $code)
                ->where('ends_at', '>', now())->when($offer, fn ($query) => $query->whereKeyNot($offer->id))->exists()) {
                throw ValidationException::withMessages(['code' => 'این کد از قبل برای جشنواره‌ای در همین ربات ثبت شده است.']);
            }
            $start = $this->panelDate($data['starts_at']);
            $end = $this->panelDate($data['ends_at']);
            if ($end->lte(now())) {
                throw ValidationException::withMessages(['ends_at' => 'زمان پایان باید بعد از زمان فعلی باشد.']);
            }
            if ($offer && $pricing->orders($offer->id)->count() > $data['capacity']) {
                throw ValidationException::withMessages(['capacity' => 'ظرفیت نمی‌تواند کمتر از مجموع سفارش‌های فروخته‌شده و رزروشده باشد.']);
            }

            $offer ??= new UserBotOffer(['setting_id' => $setting->id]);
            $offer->fill([
                'title' => $data['title'], 'mode' => 'paused',
                'percent' => $data['percent'],
                'code' => $code, 'scope' => $data['scope'], 'plan_keys' => $data['scope'] === 'all' ? [] : $keys,
                'capacity' => $data['capacity'], 'buyer_limit' => $data['buyer_limit'] ?? null,
                'starts_at' => $start, 'ends_at' => $end,
            ])->save();
            return $offer;
        }, 3);

        return response()->json($this->serialize($offer, $pricing));
    }

    public function toggle(Request $request, UserBotOffers $pricing, int $offerId)
    {
        $setting = $this->requireCampaignAccess($request);
        $offer = DB::transaction(function () use ($setting, $offerId) {
            $this->lockCampaignAccess($setting);
            $offer = $this->findOffer($setting, $offerId);
            if (!in_array($offer->mode, ['paused', 'active'], true) || $offer->ends_at->lte(now())) {
                throw ValidationException::withMessages(['mode' => 'برای تغییر وضعیت، جشنواره را ویرایش کنید.']);
            }
            if ($offer->mode === 'paused' && $offer->code !== null
                && UserBotOffer::query()->listed()->where('setting_id', $setting->id)->where('code', $offer->code)
                    ->whereKeyNot($offer->id)->where('ends_at', '>', now())->exists()) {
                throw ValidationException::withMessages(['code' => 'این کد از قبل برای جشنواره‌ای در همین ربات ثبت شده است.']);
            }
            $offer->update(['mode' => $offer->mode === 'active' ? 'paused' : 'active']);
            return $offer;
        }, 3);

        return response()->json($this->serialize($offer, $pricing));
    }

    public function remove(Request $request, int $offerId)
    {
        $setting = $this->requireCampaignAccess($request);
        DB::transaction(function () use ($setting, $offerId) {
            $this->lockCampaignAccess($setting);
            $offer = UserBotOffer::query()->where('setting_id', $setting->id)->findOrFail($offerId);
            // Existing orders keep the link to the offer that priced them.
            $offer->update(['mode' => UserBotOffer::REMOVED]);
        }, 3);

        return response()->noContent();
    }

    private function setting(Request $request): ?UserBotSetting
    {
        $owner = UserBotSettingsController::resolveOwner($request);
        return UserBotSetting::query()->where('owner_type', $owner['type'])->where('owner_id', $owner['id'])->first();
    }

    private function requireCampaignAccess(Request $request): UserBotSetting
    {
        $setting = $this->setting($request);
        abort_unless($setting?->campaignsAvailable(), 403, 'ابتدا ربات تلگرام کاربران را فعال کنید.');

        return $setting;
    }

    private function lockCampaignAccess(UserBotSetting $setting): void
    {
        $current = UserBotSetting::query()->lockForUpdate()->findOrFail($setting->id);
        abort_unless($current->campaignsAvailable(), 403, 'ابتدا ربات تلگرام کاربران را فعال کنید.');
    }

    private function findOffer(UserBotSetting $setting, int $id): UserBotOffer
    {
        return UserBotOffer::query()->listed()->where('setting_id', $setting->id)->findOrFail($id);
    }

    private function panelDate(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $date, 'Asia/Tehran')->setTimezone(config('app.timezone'));
    }

    private function serialize(UserBotOffer $offer, UserBotOffers $pricing): array
    {
        $counts = $pricing->statistics($offer);
        return array_merge($offer->only([
            'id', 'title', 'mode', 'kind', 'percent', 'code', 'scope', 'plan_keys', 'capacity', 'buyer_limit',
        ]), $counts, [
            'state' => $pricing->state($offer, $counts),
            'starts_at' => $offer->starts_at->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
            'ends_at' => $offer->ends_at->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
        ]);
    }
}
