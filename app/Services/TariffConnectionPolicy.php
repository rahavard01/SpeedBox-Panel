<?php

namespace App\Services;

use App\Support\JalaliDateFormatter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class TariffConnectionPolicy
{
    // Keep the XBoard device_limit contract. null inherits; 0 is unlimited.
    public function resolve(int $planId, ?int $groupId, ?string $key): ?int
    {
        $tariff = $groupId && $key ? DB::table('panel_plan')
            ->where('tariff_group_id', $groupId)->where('plan_key', $key)->lockForUpdate()->first() : null;
        $plan = DB::table('v2_plan')->find($planId, ['device_limit', 'service_type']);
        return self::effective($plan?->service_type, $tariff?->device_limit, $plan?->device_limit);
    }

    public static function effective(?string $service, ?int $tariffLimit, ?int $planLimit): ?int
    {
        $limit = $tariffLimit ?? $planLimit;
        if ($service === 'smartdns') return 1;
        if (in_array($service, ['wireguard', 'openvpn', 'outline'], true)) {
            return max(1, min(16, $limit ?: 1));
        }
        return $limit;
    }

    public function limitsForGroups(array $groupIds): array
    {
        $rows = DB::table('panel_plan as tariff')->join('v2_plan as plan', 'plan.id', '=', 'tariff.v2_plan_id')
            ->whereIn('tariff.tariff_group_id', $groupIds)->where('tariff.enable', 1)
            ->get(['tariff.tariff_group_id', 'tariff.plan_key', 'tariff.device_limit as override', 'plan.device_limit', 'plan.service_type']);
        $limits = [];
        foreach ($rows as $row) {
            $limits[$row->tariff_group_id][$row->plan_key] = self::effective($row->service_type, $row->override, $row->device_limit);
        }
        return $limits;
    }

    public static function label(?int $limit): string
    {
        return $limit > 0 ? JalaliDateFormatter::persianDigits((string) $limit).' کاربر' : 'کاربر نامحدود';
    }

    public static function commonLabel(array $limits, array $keys): ?string
    {
        $labels = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $limits)) return null;
            $labels[] = self::label($limits[$key]);
        }
        $labels = array_values(array_unique($labels));
        return count($labels) === 1 ? $labels[0] : null;
    }

    public static function withoutLabel(string $text): string
    {
        return preg_replace('~ / (?:[۰-۹]+ کاربر|کاربر نامحدود)$~u', '', self::withoutDirection($text));
    }

    public static function displayLabel(string $text): string
    {
        if (!preg_match('/[a-z]/i', $text)
            || !preg_match('~^(.*?) / ([۰-۹]+ کاربر)(.*)$~u', $text, $parts)) {
            return $text;
        }

        return "\u{2067}{$parts[1]}\u{2069} / \u{2067}{$parts[2]}\u{2069}{$parts[3]}";
    }

    public static function withoutDirection(string $text): string
    {
        return str_replace(["\u{2067}", "\u{2069}"], '', $text);
    }

    public function validate(array $item): void
    {
        $service = !empty($item['v2_plan_id']) ? DB::table('v2_plan')->where('id', $item['v2_plan_id'])->value('service_type') : null;
        if ($service === 'smartdns' && isset($item['device_limit']) && (int) $item['device_limit'] !== 1) {
            throw new \DomainException('هر اشتراک Smart DNS یک IP عمومی مجاز دارد.');
        }
        if(in_array($service, ['wireguard','openvpn','outline'], true) && isset($item['device_limit']) && ((int)$item['device_limit']<1 || (int)$item['device_limit']>16))throw new \DomainException('تعداد پروفایل باید بین ۱ و ۱۶ باشد؛ خالی یعنی ارث‌بری از پلن.');
        Validator::make($item, ['device_limit' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:2147483647']],
            [], ['device_limit' => 'محدودیت اتصال'])->validate();
    }

    public function saved(int $groupId, string $key, array $item): void
    {
        if (array_key_exists('device_limit', $item)) {
            DB::table('panel_plan')->where('tariff_group_id', $groupId)->where('plan_key', $key)
                ->update(['device_limit' => $item['device_limit'] === null || $item['device_limit'] === '' ? null : (int) $item['device_limit']]);
        }
    }

    public function applyPlanDefault(int $planId, ?int $limit): void
    {
        DB::table('v2_user')->where('plan_id', $planId)->whereNotExists(function ($query) {
            $query->selectRaw('1')->from('panel_plan')
                ->whereColumn('panel_plan.tariff_group_id', 'v2_user.account_tariff_group_id')
                ->whereColumn('panel_plan.plan_key', 'v2_user.account_plan_key')->whereNotNull('panel_plan.device_limit');
        })->update(['device_limit' => $limit]);
    }
}
