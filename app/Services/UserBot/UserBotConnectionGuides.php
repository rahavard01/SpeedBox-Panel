<?php

namespace App\Services\UserBot;

use App\Models\UserBotSetting;
use App\Services\PartnerTariffAccessService;
use App\Services\RuntimeSetting;
use App\Services\SubscriptionServiceType;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class UserBotConnectionGuides
{
    public const PLATFORMS = [
        'ios' => 'iOS', 'android' => 'Android', 'windows' => 'Windows',
        'android_tv' => 'Android TV', 'macos' => 'macOS', 'linux' => 'Linux', 'ps5' => 'PlayStation 5',
    ];

    private const LEGACY = ['ios' => 'help_ios', 'android' => 'help_android', 'windows' => 'help_windows'];

    public function catalog(): array
    {
        $services = [];
        foreach (SubscriptionServiceType::LABELS as $key => $label) {
            $devices = array_keys(config('subscription-guides.'.$key, []));
            $services[$key] = [
                'label' => match ($key) { 'ikev2' => 'IKEv2', 'l2tp' => 'L2TP', default => $label },
                'platforms' => array_intersect_key(self::PLATFORMS, array_flip($devices)),
            ];
        }

        return $services;
    }

    public function availableTo(string $type, int $id): array
    {
        $owner = DB::table('panel_users')->find($id);
        if (!$owner || (((int) $owner->role === 1 ? 'admin' : 'partner') !== $type)) return [];

        $access = app(PartnerTariffAccessService::class);
        $plans = $access->applyVisibleGroups(DB::table('panel_plan as pp')
            ->join('panel_tariff_groups as g', 'g.id', '=', 'pp.tariff_group_id')
            ->join('v2_plan as p', 'p.id', '=', 'pp.v2_plan_id')
            ->where('pp.enable', 1)->where('g.enable', 1)->where('pp.plan_key', '<>', 'gig'), $owner, 'g')
            ->select('p.*', 'g.group_type as guide_group_type')->get();
        $available = [];
        foreach ($plans as $plan) {
            $service = SubscriptionServiceType::of($plan);
            if (!isset($available[$service])
                && $access->canCreateType($owner, $plan->guide_group_type)
                && SubscriptionServiceType::available($plan)) {
                $available[$service] = true;
            }
        }

        return array_intersect_key($this->catalog(), $available);
    }

    public function editor(?array $owner = null): array
    {
        $services = $owner === null ? $this->catalog() : $this->availableTo($owner['type'], $owner['id']);
        $setting = $owner === null ? null : UserBotSetting::query()
            ->where('owner_type', $owner['type'])->where('owner_id', $owner['id'])->first();

        foreach ($services as $key => &$service) {
            $service['defaults'] = $this->defaults($key);
            $service['overrides'] = $owner ? $this->overrides($owner['type'], $owner['id'], $key, $setting) : [];
        }
        unset($service);

        return $services;
    }

    public function forBot(UserBotSetting $setting): array
    {
        $published = [];
        foreach ($this->availableTo($setting->owner_type, (int) $setting->owner_id) as $key => $service) {
            $guides = array_replace(
                $this->defaults($key),
                $this->overrides($setting->owner_type, (int) $setting->owner_id, $key, $setting),
            );
            if ($guides) {
                $published[$key] = ['label' => $service['label'], 'guides' => $guides];
            }
        }

        return $published;
    }

    public function save(string $service, array $guides, ?array $owner = null): array
    {
        $text = $this->clean($service, $guides);
        $key = $owner ? $this->ownerKey($owner['type'], $owner['id'], $service) : $this->defaultKey($service);
        try {
            RuntimeSetting::set($key, $text, 'user_bot_connection_guides');
        } catch (UniqueConstraintViolationException) {
            RuntimeSetting::set($key, $text, 'user_bot_connection_guides');
        }

        return $text;
    }

    private function defaults(string $service): array
    {
        $stored = RuntimeSetting::get($this->defaultKey($service));
        return is_array($stored) ? $this->clean($service, $stored)
            : ($service === 'v2ray' ? $this->legacy($this->legacyDefault()) : []);
    }

    private function overrides(string $type, int $id, string $service, ?UserBotSetting $setting): array
    {
        $stored = RuntimeSetting::get($this->ownerKey($type, $id, $service));
        if (is_array($stored)) return $this->clean($service, $stored);
        if ($service !== 'v2ray' || !$setting) return [];
        // The admin record that supplied the previous common defaults continues to inherit them.
        if ($type === 'admin' && $setting->id === $this->legacyDefault()?->id) return [];

        return $this->legacy($setting);
    }

    private function legacyDefault(): ?UserBotSetting
    {
        return UserBotSetting::query()->where('owner_type', 'admin')
            ->whereIn('owner_id', DB::table('panel_users')->where('role', 1)->select('id'))
            ->where(fn ($q) => $q->where('help_ios', '<>', '')->orWhere('help_android', '<>', '')->orWhere('help_windows', '<>', ''))
            ->orderByDesc('updated_at')->orderByDesc('id')->first();
    }

    private function legacy(?UserBotSetting $setting): array
    {
        $result = [];
        foreach (self::LEGACY as $platform => $field) {
            $result[$platform] = $setting?->{$field};
        }

        return $this->clean('v2ray', $result);
    }

    private function clean(string $service, array $guides): array
    {
        $platforms = $this->catalog()[$service]['platforms'] ?? [];
        $text = array_map(fn ($value) => is_string($value) ? trim($value) : '', array_intersect_key($guides, $platforms));
        return array_filter($text, fn ($value) => $value !== '');
    }

    private function defaultKey(string $service): string
    {
        return 'user_bot_guides.default.'.$service;
    }

    private function ownerKey(string $type, int $id, string $service): string
    {
        return 'user_bot_guides.'.$type.'.'.$id.'.'.$service;
    }
}
