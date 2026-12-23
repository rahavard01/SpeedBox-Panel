<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
final class SubscriptionServiceType {
    public static function of(?object $row): string { return $row->service_type ?? 'v2ray'; }
    public const LABELS = ['v2ray' => 'V2Ray', 'wireguard' => 'WireGuard', 'anyconnect' => 'AnyConnect', 'openvpn' => 'OpenVPN', 'ikev2' => 'L2TP / IKEv2', 'l2tp' => 'L2TP / IKEv2', 'outline' => 'Outline', 'smartdns' => 'Smart DNS'];
    public const BOT_LABELS = ['v2ray' => '🌐 V2Ray', 'wireguard' => '🛡 WireGuard', 'anyconnect' => '🛡 AnyConnect', 'openvpn' => '🛡 OpenVPN', 'ikev2' => '🛡 L2TP / IKEv2', 'l2tp' => '🛡 L2TP / IKEv2', 'outline' => '🛡 Outline', 'smartdns' => '🌐 Smart DNS'];

    public static function label(string $type): string
    {
        return self::LABELS[$type] ?? self::LABELS['v2ray'];
    }

    public static function instanceColumn(string $type): ?string
    {
        return match ($type) {
            'wireguard' => 'wireguard_instance_id',
            'anyconnect' => 'anyconnect_instance_id',
            'openvpn' => 'openvpn_instance_id',
            'ikev2', 'l2tp' => 'ipsec_instance_id',
            'outline' => 'outline_instance_id',
            'smartdns' => 'smart_dns_instance_id',
            default => null,
        };
    }

    public static function binding(object $plan): array
    {
        $column = self::instanceColumn(self::of($plan));
        $binding = $column ? [$column => $plan->{$column} ?? null] : [];
        if (property_exists($plan, 'vpn_countries') && VpnCountries::kind(self::of($plan))) $binding['vpn_countries'] = $plan->vpn_countries;
        return $binding;
    }

    public static function sameServer(object $user, object $plan): bool
    {
        $type = self::of($user);
        if ($type !== self::of($plan)) return false;
        $column = self::instanceColumn($type);
        if (VpnCountries::kind($type)) return VpnCountries::ids($user) === VpnCountries::ids($plan);
        return $column === null || (int) ($user->{$column} ?? 0) === (int) ($plan->{$column} ?? 0);
    }

    public static function same(object $user, int $planId): void {
        $plan=DB::table('v2_plan')->find($planId);
        if (!$plan || self::of($user)!==self::of($plan)) throw new \DomainException('تمدید فقط با سرویس فعلی حساب مجاز است؛ برای سرویس دیگر خرید جدید انجام دهید.');
        $column = self::instanceColumn(self::of($user));
        if ($column && !(int) ($user->{$column} ?? 0) && app(SubscriptionReservationService::class)->ended($user)) return;
        if (VpnCountries::kind(self::of($plan)) && (int)($user->plan_id ?? 0) === $planId) return;
        if (IpsecService::type($plan) && !self::sameServer($user, $plan)) {
            throw new \DomainException('تمدید فقط روی همان سرویس IPsec مجاز است.');
        }
        if (self::of($plan) === 'outline' && !self::sameServer($user, $plan)) {
            throw new \DomainException('تمدید Outline باید روی همان سرویس انجام شود.');
        }
        if (self::of($plan) === 'smartdns' && !self::sameServer($user, $plan)) {
            throw new \DomainException('تمدید Smart DNS باید روی همان سرویس انجام شود.');
        }
        if (self::of($plan)==='wireguard' && !self::sameServer($user,$plan)) throw new \DomainException('تمدید وایرگارد باید روی همان سرور باشد؛ جابه‌جایی نیازمند انتقال حساب است.');
        if (self::of($plan) === 'openvpn' && !self::sameServer($user, $plan)) {
            throw new \DomainException('تمدید OpenVPN باید روی همان سرویس انجام شود.');
        }
        if (self::of($plan) === 'anyconnect' && !self::sameServer($user, $plan)) {
            throw new \DomainException('تمدید AnyConnect باید روی همان سرور انجام شود.');
        }
    }
    public static function available(object $plan): bool
    {
        try { self::ready($plan); return true; }
        catch (\DomainException $e) { return false; }
    }

    public static function botPlanReady(string $raw): bool
    {
        $key = $raw; $groupId = null;
        if (preg_match('/^(\d+)_(.+)$/', $raw, $m)) { $groupId = (int) $m[1]; $key = $m[2]; }
        if ($key === 'traffic_gig') $key = 'gig';
        // Extra traffic is priced by its tariff, not by a separate technical plan.
        // The caller validates the existing account's own plan and service readiness.
        if ($key === 'gig') {
            $q = DB::table('panel_plan as pp')->join('panel_tariff_groups as g', 'g.id', '=', 'pp.tariff_group_id')
                ->where('pp.enable', 1)->where('g.enable', 1)->where('g.group_type', 'time')->where('pp.plan_key', 'gig');
            if ($groupId) $q->where('g.id', $groupId);
            else $q->where('g.is_default', 1);
            return $q->exists();
        }
        $q = DB::table('panel_plan as pp')->join('panel_tariff_groups as g', 'g.id', '=', 'pp.tariff_group_id')
            ->join('v2_plan as p', 'p.id', '=', 'pp.v2_plan_id')
            ->where('pp.enable', 1)->where('g.enable', 1)->where('pp.plan_key', $key)->select('p.*');
        if ($groupId) $q->where('g.id', $groupId);
        else $q->where('g.is_default', 1)->where('g.group_type', $key === 'volume_gig' ? 'volume' : 'time');
        $plan = $q->first();
        return $plan && self::available($plan);
    }

    public static function ready(object $plan): void {
        if (!empty($plan->vpn_countries)) {
            foreach (VpnCountries::ids($plan) as $id) {
                $target = VpnCountries::choose($plan,$id);
                $target->vpn_countries = null;
                self::ready($target);
            }
            return;
        }
        if (IpsecService::type($plan)) {
            $instance = \App\Models\IpsecInstance::find($plan->ipsec_instance_id ?? null);
            if (!$instance?->isReady('ikev2') || !$instance->supports('l2tp')) throw new \DomainException('سرویس IPsec هنوز آماده فروش نیست.');
            return;
        }
        if (self::of($plan) === 'outline') {
            $instance = \App\Models\OutlineInstance::find($plan->outline_instance_id ?? null);
            if (!$instance?->isReady()) throw new \DomainException('سرویس Outline هنوز آماده فروش نیست.');
            return;
        }
        if (self::of($plan) === 'smartdns') {
            $instance = \App\Models\SmartDnsInstance::find($plan->smart_dns_instance_id ?? null);
            if (!$instance?->isReady()) throw new \DomainException('سرویس Smart DNS هنوز آماده فروش نیست.');
            return;
        }
        if (self::of($plan) === 'openvpn') {
            $pool = \App\Models\OpenVpnInstance::find($plan->openvpn_instance_id ?? null);
            if (!$pool?->isReady()) throw new \DomainException('سرویس OpenVPN هنوز آماده فروش نیست.');
            return;
        }
        if (self::of($plan) === 'anyconnect') {
            $instance = \App\Models\AnyConnectInstance::find($plan->anyconnect_instance_id ?? null);
            if (!$instance?->isReady()) throw new \DomainException('سرویس AnyConnect هنوز آماده فروش نیست.');
            return;
        }
        if (self::of($plan)!=='wireguard') return;
        if(!extension_loaded('sodium'))throw new \DomainException('افزونه sodium در PHP پنل برای مدیریت کلیدهای وایرگارد لازم است.');
        $i=\App\Models\WireGuardInstance::find($plan->wireguard_instance_id);
        if (!$i || !$i->enabled || $i->status!=='ready' || !$i->last_synced_at || $i->last_synced_at->lt(now()->subMinutes(3))) throw new \DomainException('سرویس وایرگارد هنوز آماده فروش نیست یا همگام‌سازی آن متوقف شده است.');
    }
}
