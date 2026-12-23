<?php

namespace App\Services\UserBot;

use App\Models\{UserBotAccount, UserBotPlan, UserBotSession, UserBotSetting};
use App\Services\{AccountTariffResolver, BotAccountMessages, RuntimeSetting, SubscriptionReservationService, SubscriptionServiceType, SubscriptionValidity};
use App\Services\Growth\{Campaigns, ContestBot, GiftBot, Gifts, WheelBot};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class BotAccounts
{
    public const MINE = '👥 اکانت‌های من';
    public const INFO = '👤 مشاهده اطلاعات کاربری';
    public const RENEW = '🔄 تمدید اکانت';
    public const TRAFFIC = '➕ خرید ترافیک';
    public const ADD = '➕ افزودن اکانت';
    public const ALIAS = '🏷 نام نمایشی';
    public const CLEAR = '🗑 حذف نام نمایشی';
    public const REMOVE = '🚪 خروج از اکانت';
    public const ALL = '🚪 خروج از همه اکانت‌ها';
    public const BACK = '⬅️ بازگشت';

    private ?Collection $plans = null;
    private array $targets = [];

    public function __construct(private UserBotSetting $setting, private UserBotSession $session) {}

    public static function valid(UserBotAccount $link, object $user, UserBotSetting $setting): bool
    {
        $resolver = app(UserBotAccountResolver::class);
        $token = $resolver->extractToken($link->account_sub_link);
        return $link->user_id === (int) $user->id && $token
            && hash_equals((string) ($user->token ?? $user->uuid ?? ''), $token)
            && $resolver->belongsToOwner($setting, $user);
    }

    public function save(int $id, string $url): UserBotAccount
    {
        $link = UserBotAccount::firstOrCreate(['session_id' => $this->session->id, 'user_id' => $id], ['account_sub_link' => $url]);
        if ($link->account_sub_link !== $url) $link->update(['account_sub_link' => $url]);
        $this->session->update(['is_logged_in' => true]);
        return $link;
    }

    public function links()
    {
        return UserBotAccount::where('session_id', $this->session->id);
    }

    public function entries(): Collection
    {
        $links = $this->links()->orderBy('id')->get();
        $users = DB::table('v2_user')->whereIn('id', $links->pluck('user_id'))->get()->keyBy('id');
        $entries = collect();
        foreach ($links as $link) {
            $user = $users->get($link->user_id);
            if (!$user || !self::valid($link, $user, $this->setting)) {
                $this->links()->whereKey($link->id)->where('account_sub_link', $link->account_sub_link)->delete();
                continue;
            }
            $entries->put($link->id, (object) ['link' => $link, 'user' => $user]);
        }
        return $entries;
    }

    public function select(object $entry): bool
    {
        $resolved = app(UserBotAccountResolver::class)->findCurrent($this->setting, $entry->link->account_sub_link);
        if (!$resolved || (int) $resolved['snapshot']['id'] !== $entry->link->user_id) return false;
        $this->session->update(['account_email' => $resolved['email'], 'account_sub_link' => $resolved['sub_link'],
            'account_snapshot' => $resolved['snapshot'], 'is_logged_in' => true, 'state' => null, 'state_data' => null]);
        return true;
    }

    private function plans(): Collection
    {
        return $this->plans ??= UserBotPlan::orderedForSetting($this->setting->id)
            ->filter(fn ($p) => $p->price > 0 && UserBotPlan::availableTo($this->setting, $p->plan_key));
    }

    public function renewalPlans(object $user): Collection
    {
        $service = app(SubscriptionReservationService::class);
        $giftVolume=\App\Services\Growth\Gifts::isTrial($user) && app(AccountTariffResolver::class)->isVolume($user);
        return $this->plans()->filter(function ($p) use ($user, $service, $giftVolume) {
            $key = UserBotPlan::normalizedKey($p->plan_key);
            if (!in_array($key, $giftVolume ? ['volume_gig'] : ['1m', '3m', '6m', '12m'], true) || str_contains($p->title, 'تست')) return false;
            $group = UserBotPlan::groupId($p->plan_key) ?: app(UserBotOrderProcessor::class)->parsePlanKey($p->plan_key)[0];
            $cacheKey = $group.'_'.$key;
            $plan = $this->targets[$cacheKey] ??= DB::table('panel_plan as pp')
                ->join('v2_plan as p', 'p.id', '=', 'pp.v2_plan_id')->where('pp.tariff_group_id', $group)
                ->where('pp.plan_key', $key)->where('pp.enable', 1)->first(['p.*']) ?: false;
            if (!$plan || !SubscriptionServiceType::sameServer($user, $plan)) return false;
            return $service->ended($user) || !$service->periodic($user)
                || in_array((int) RuntimeSetting::get('renew_order_event_id', 2), [2, 3], true)
                || $service->periodic((object) ['plan_id' => $plan->id]) === $service->periodic($user);
        })->values();
    }

    public function allows(object $user, string $action): bool
    {
        if (!in_array($action, [self::RENEW, self::TRAFFIC], true)) return true;
        if ($action === self::TRAFFIC && \App\Services\Growth\Gifts::isTrial($user)) return false;
        $service = app(SubscriptionReservationService::class);
        $volume = app(AccountTariffResolver::class)->isVolume($user);
        if ($volume || $action === self::RENEW) {
            try {
                $service->assertAvailable($user);
            } catch (\DomainException) {
                return false;
            }
        }
        if ($action === self::RENEW) return (!$volume || \App\Services\Growth\Gifts::isTrial($user)) && $this->renewalPlans($user)->isNotEmpty();
        if (($user->service_type ?? '') === 'smartdns' || (!$volume && (!$service->periodic($user)
            || !SubscriptionValidity::unexpired($user->expired_at ?? null)))) return false;
        $owner = DB::table('panel_users')->find($this->setting->owner_id);
        $access = app(\App\Services\PartnerTariffAccessService::class);
        if (!$owner || !$access->canCreateType($owner, $volume ? 'volume' : 'time')) return false;
        if (!$volume && !$access->canSeeTariffGroup($owner, (int) (app(AccountTariffResolver::class)->group($user)->id ?? 0))) return false;
        return app(UserBotTrafficPricing::class)->forAccount($this->plans(), $user)->isNotEmpty();
    }

    public static function label(object $entry): string
    {
        $u = $entry->user;
        $total = ($u->service_type ?? '') === 'smartdns' ? 0 : (int) ($u->transfer_enable ?? 0);
        $used = (int) ($u->u ?? 0) + (int) ($u->d ?? 0);
        $red = !empty($u->banned) || !SubscriptionValidity::unexpired($u->expired_at ?? null) || ($total && $used >= $total);
        $yellow = ($total && $used >= $total * .8) || !SubscriptionValidity::unexpired($u->expired_at ?? null, time() + 86400);
        return ($red ? '🔴 ' : ($yellow ? '🟡 ' : '🟢 ')).($entry->link->alias ?: html_entity_decode(BotAccountMessages::username($u)));
    }

    private function hasOpenReward(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('growth_gifts')
            && Gifts::history($this->session)->whereIn('state', ['pending', 'ready'])
                ->where(fn ($q) => $q->whereNull('claim_by')->orWhere('claim_by', '>', time()))->exists();
    }

    public function guestHome(bool $volume): array
    {
        $keyboard = UserBotKeyboard::guest((bool) $this->setting->active_users_only, $volume);
        $store = \App\Services\Store\StoreBot::rows($this->setting,$this->session);
        if ($store) {
            $pos = array_search(['📘 راهنمای اتصال'],$keyboard['keyboard'],true);
            array_splice($keyboard['keyboard'],$pos===false ? count($keyboard['keyboard']) : $pos,0,$store);
        }
        // A sender may have removed the last linked account while a reward was pending.
        if ($this->hasOpenReward() && Campaigns::live($this->setting)->isEmpty()) {
            $keyboard['keyboard'][] = [GiftBot::HISTORY];
        }
        foreach (WheelBot::rows($this->setting,$this->session) as $row) $keyboard['keyboard'][]=$row;
        return $keyboard;
    }

    public function home(): array
    {
        $entries = $this->entries();
        if ($entries->isEmpty()) {
            $this->session->update(['is_logged_in' => false, 'account_snapshot' => null, 'account_email' => null, 'account_sub_link' => null]);
            $type = DB::table('panel_users')->where('id', $this->setting->owner_id)->value('partner_plan_type');
            return $this->guestHome($type === 'volume');
        }
        $rows = [['🛒 خرید اکانت']];
        if ($entries->contains(fn ($e) => $this->allows($e->user, self::RENEW))) $rows[0][] = self::RENEW;
        if ($entries->contains(fn ($e) => $this->allows($e->user, self::TRAFFIC))) $rows[] = [self::TRAFFIC];
        $gift = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('growth_gifts')) {
            if (Campaigns::live($this->setting)->isNotEmpty()) {
                $gift = [[GiftBot::MENU]];
            } elseif ($this->hasOpenReward()) {
                $gift = [[GiftBot::HISTORY]];
            }
        }
        return UserBotKeyboard::reply([...$rows, [self::INFO], [self::MINE], ...\App\Services\Store\StoreBot::rows($this->setting,$this->session), ...$gift, ...ContestBot::rows($this->setting,$this->session), ...WheelBot::rows($this->setting,$this->session), ['📘 راهنمای اتصال'], ['❓ سوالات متداول', '💬 پشتیبانی']]);
    }
}
