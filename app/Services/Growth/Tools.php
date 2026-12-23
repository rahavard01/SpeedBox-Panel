<?php

namespace App\Services\Growth;

use Illuminate\Support\Facades\DB;

final class Tools
{
    public static function active(string $kind, int $owner): ?array
    {
        return null;
    }

    public static function events(string $kind, ?int $owner = null)
    {
        return DB::table('growth_events')->where('kind', $kind)->when($owner !== null, fn ($q) => $q->where('owner', $owner));
    }

    public static function record(string $kind, string $key, int $owner, string $state, array $details = [], array $fields = []): int
    {
        return DB::table('growth_events')->insertGetId($fields + compact('kind', 'owner', 'state') + ['details' => json_encode($details, JSON_THROW_ON_ERROR), 'event_key' => $kind.':'.$key, 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function orders(int|array $setting, ?int $member = null)
    {
        return DB::table('user_bot_orders as o')->leftJoin('speedbox_subscription_reservations as r', 'r.bot_order_id', '=', 'o.id')
            ->whereIntegerInRaw('o.setting_id', (array) $setting)->when($member, fn ($q) => $q->where('o.session_id', $member))
            ->whereIn('o.order_type', ['renew_account', 'buy_account'])->whereNotNull('o.payment_confirmed_at')->where('o.amount', '>', 0)->where('o.status', 'done')
            ->where('o.plan_key', 'not like', '%test')
            ->where(fn ($q) => $q->whereNull('r.id')->orWhere('r.state', 'activated'))
            ->selectRaw('o.*, COALESCE(r.activated_at,o.approved_at,o.payment_confirmed_at) as effective, r.id as reservation');
    }

    public static function valid(object $o): bool
    {
        $p = json_decode($o->payload ?? '{}', true);

        return empty($p['refunded']) && empty($p['reservation_cancelled']) && (empty($p['reserved']) || ! empty($o->reservation));
    }
}
