<?php

namespace App\Models;

use App\Services\PartnerTariffAccessService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class UserBotPlan extends Model
{
    protected $fillable = [
        'setting_id',
        'plan_key',
        'group_name',
        'title',
        'price',
        'description',
        'is_enabled',
    ];

    protected $casts = [
        'price' => 'integer',
        'is_enabled' => 'boolean',
    ];

    public static function orderedForSetting(int $settingId)
    {
        $groups = \Illuminate\Support\Facades\DB::table('panel_tariff_groups')->get()->keyBy('id');
        $defaultTime = $groups->first(fn ($g) => $g->group_type === 'time' && $g->is_default);
        $defaultVolume = $groups->first(fn ($g) => $g->group_type === 'volume' && $g->is_default);
        $periods = ['test' => 0, '1m' => 1, '3m' => 2, '6m' => 3, '12m' => 4, 'gig' => 5, 'traffic_gig' => 5, 'volume_gig' => 0];

        return static::where('setting_id', $settingId)->where('is_enabled', true)->get()
            ->sortBy(function ($plan) use ($groups, $defaultTime, $defaultVolume, $periods) {
                $key = (string) $plan->plan_key;
                preg_match('/^(\d+)_(.+)$/', $key, $match);
                $period = $match[2] ?? $key;
                $group = isset($match[1]) ? $groups->get((int) $match[1])
                    : ($period === 'volume_gig' ? $defaultVolume : $defaultTime);
                return [
                    ($group->group_type ?? ($period === 'volume_gig' ? 'volume' : 'time')) === 'volume' ? 1 : 0,
                    (int) ($group->sort_order ?? PHP_INT_MAX),
                    (int) ($group->id ?? PHP_INT_MAX),
                    $periods[$period] ?? 99,
                    (int) $plan->id,
                ];
            })->values();
    }

    public static function availableTo(UserBotSetting $setting, string $planKey): bool
    {
        if (!\App\Services\SubscriptionServiceType::botPlanReady($planKey)) return false;
        $groupId = self::groupId($planKey);

        if (!$groupId) {
            return true;
        }

        $normalizedKey = self::normalizedKey($planKey);

        $planIsActive = DB::table("panel_plan as p")
            ->join("panel_tariff_groups as g", "g.id", "=", "p.tariff_group_id")
            ->where("p.tariff_group_id", (int) $groupId)
            ->where("p.plan_key", $normalizedKey)
            ->where("p.enable", 1)
            ->where("g.enable", 1)
            ->when($normalizedKey !== 'gig', fn ($query) => $query->whereNotNull('p.v2_plan_id'))
            ->exists();

        if (!$planIsActive) {
            return false;
        }

        $owner = DB::table("panel_users")
            ->where("id", (int) $setting->owner_id)
            ->first();

        if (!$owner) {
            return false;
        }

        return app(PartnerTariffAccessService::class)->canSeeTariffGroup($owner, (int) $groupId);
    }

    public static function groupId(string $planKey): ?int
    {
        $key = strtolower(trim($planKey));

        if (preg_match('/^(\d+)_/', $key, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    public static function normalizedKey(string $planKey): string
    {
        $key = strtolower(trim($planKey));

        if (preg_match('/^\d+_(volume_gig|traffic_gig|test|1m|3m|6m|12m|gig)$/', $key, $m)) {
            return $m[1] === 'traffic_gig' ? 'gig' : $m[1];
        }

        return $key;
    }
}
