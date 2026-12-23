<?php

namespace App\Services;

use App\Models\{UserBotOrder, WireGuardInstance, WireGuardPeer};
use App\Services\UserBot\{UserBotCardPaymentIntentService, UserBotOrderProcessor};
use Illuminate\Support\Facades\{DB, Schema};

final class WireGuardCapacity
{
    public static function limit(string $network): int
    {
        return match (explode('/', $network)[1] ?? '') {
            '20' => 4000,
            '24' => 250,
            default => throw new \DomainException('شبکه داخلی وایرگارد معتبر نیست.'),
        };
    }

    // The order itself owns the hold. Expiration, rejection and cancellation
    // work even for bulk status changes, without a background cleanup job.
    private static function holds()
    {
        return DB::table('user_bot_orders')->whereNotNull('wg_hold_instance')
            ->where(function ($q) {
                $q->whereIn('status', ['pending','card_processing','card_retry_pending','crypto_processing','crypto_retry_pending','crypto_paid','paid','crypto_confirming'])
                    ->orWhere(fn ($q) => $q->whereIn('status', ['card_waiting_payment','crypto_pending','crypto_checking','crypto_waiting_payment','crypto_waiting'])
                        ->where('wg_hold_until', '>', now()));
            });
    }

    private const SLOTS = 'speedbox_wg_country_slots';

    // Count only the capacity not already backed by allocated peers.
    public static function allocateCountries(object $user, int $future = 0): void
    {
        if (!Schema::hasTable(self::SLOTS)) return;
        self::allocateBatch([$user], $future);
    }

    /** Account rows are already locked. Keep enough capacity for paid reservations too. */
    public static function allocateBatch(array $users, int $future = 0): void
    {
        if (!$users) return;
        $uids = array_column($users, 'id');
        $pending = DB::table('speedbox_subscription_reservations')->whereIn('reserved_user_id', $uids)
            ->lockForUpdate()->pluck('snapshot','reserved_user_id');
        $required = [];
        foreach ($users as $user) {
            foreach (VpnCountries::ids($user) as $id) {
                $required[$id][$user->id] = max(1,min(16,max((int)$user->device_limit,$future)));
            }
            if (!$pending->has($user->id)) continue;
            $next = json_decode($pending[$user->id],true,512,JSON_THROW_ON_ERROR)['update'] ?? [];
            $next = (object) array_replace((array)$user, $next);
            foreach (VpnCountries::ids($next) as $id) {
                $required[$id][$user->id] = max($required[$id][$user->id] ?? 0, max(1,min(16,(int)$next->device_limit)));
            }
        }
        ksort($required, SORT_NUMERIC);
        $instances = WireGuardInstance::whereKey(array_keys($required))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        DB::table(self::SLOTS)->whereIn('user_id',$uids)->delete();
        foreach ($required as $id=>$limits) {
            $instance = $instances->get($id);
            if (!$instance) throw new \DomainException('سرویس وایرگارد موجود نیست.');
            $counts = WireGuardPeer::where('instance_id',$id)->whereIn('user_id',array_keys($limits))
                ->selectRaw('user_id, count(*) as n')->groupBy('user_id')->lockForUpdate()->pluck('n','user_id');
            $slots = [];
            foreach ($limits as $uid=>$limit) {
                $n = $limit - $counts->get($uid,0);
                if ($n > 0) $slots[] = ['instance_id'=>$id,'user_id'=>$uid,'slots'=>$n];
            }
            if (!$slots) continue;
            if (!self::check($instance,array_sum(array_column($slots,'slots')))) {
                throw new \DomainException('ظرفیت کافی برای این طرح وایرگارد وجود ندارد.');
            }
            DB::table(self::SLOTS)->insert($slots);
        }
    }

    public static function reserved(int $user, int $instance): int
    {
        if (!Schema::hasTable(self::SLOTS)) return 0;
        return (int) DB::table(self::SLOTS)->where(['user_id'=>$user,'instance_id'=>$instance])->lockForUpdate()->value('slots');
    }

    public static function materialize(int $user, int $instance, int $needed): void
    {
        if (!Schema::hasTable(self::SLOTS)) return;
        $q = DB::table(self::SLOTS)->where(['user_id'=>$user,'instance_id'=>$instance]);
        $slots = (int)$q->lockForUpdate()->value('slots');
        if ($slots > $needed) $q->decrement('slots',$needed);
        elseif ($slots) $q->delete();
    }

    private static function extra(bool $lock = false, ?int $instance = null, bool $ordersOnly = false): array
    {
        if (!Schema::hasTable(self::SLOTS)) return [];
        $query = DB::table(self::SLOTS)->whereIn('user_id',DB::table('v2_user')->select('id'));
        if ($instance) $query->where('instance_id',$instance);
        $totals = [];
        if (!$ordersOnly) {
            if ($lock) $query->lockForUpdate();
            $totals = $query->selectRaw('instance_id, SUM(slots) as total')->groupBy('instance_id')->pluck('total','instance_id')->all();
        }
        if (Schema::hasColumn('user_bot_orders','wg_country_holds')) {
            $orders = self::holds()->whereNotNull('wg_country_holds');
            if ($lock) $orders->lockForUpdate();
            foreach ($orders->pluck('wg_country_holds') as $json) {
                foreach (json_decode($json,true) as $id=>$n) $totals[$id] = ($totals[$id] ?? 0) + $n;
            }
        }
        return $totals;
    }

    public static function totals(): array
    {
        $totals = self::extra();
        if (!Schema::hasColumn('user_bot_orders','wg_hold_instance')) return $totals;
        $primary = self::holds()->groupBy('wg_hold_instance')
            ->selectRaw('wg_hold_instance, sum(wg_hold_slots) as slots')->pluck('slots','wg_hold_instance')->all();
        foreach ($primary as $id=>$n) $totals[$id] = ($totals[$id] ?? 0) + $n;
        return $totals;
    }

    // The caller owns the instance row lock. Use current reads also inside an
    // older repeatable-read wallet transaction, never a pre-lock snapshot.
    public static function check(WireGuardInstance $instance, int $needed): bool
    {
        if ($needed <= 0) return true;
        $held = Schema::hasColumn('user_bot_orders','wg_hold_instance') ? self::holds()->where('wg_hold_instance', $instance->id)
            ->lockForUpdate()->pluck('wg_hold_slots')->sum() : 0;
        $used = WireGuardPeer::where('instance_id', $instance->id)->lockForUpdate()->count();
        return $used + $held + (self::extra(true,$instance->id)[$instance->id] ?? 0) + $needed <= self::limit($instance->network);
    }

    public static function plan(string $raw): ?object
    {
        if (!$raw || preg_match('/^(?:\d+_)?(?:traffic_)?gig$/D',$raw)) return null;
        if (!Schema::hasTable('speedbox_wireguard_instances')) return null;
        [$group, $key] = app(UserBotOrderProcessor::class)->parsePlanKey($raw);
        return DB::table('panel_plan as pp')->join('v2_plan as p', 'p.id', '=', 'pp.v2_plan_id')
            ->where('pp.tariff_group_id', $group)->where('pp.plan_key', $key === '1m_noexp' ? '1m' : $key)
            ->where('pp.enable', 1)->where('p.service_type', 'wireguard')
            ->first(['p.*','pp.device_limit as tariff_limit']);
    }

    public static function reserve(UserBotOrder $order): void
    {
        if (!in_array($order->order_type, ['buy_account','renew_account','buy_traffic'], true)) return;
        $plan = self::plan((string) $order->plan_key);
        if (!$plan) return;
        $user = $order->order_type === 'buy_account' ? null :
            DB::table('v2_user')->where('email', $order->account_email)->lockForUpdate()->first();
        $instance = WireGuardInstance::whereKey($plan->wireguard_instance_id)->lockForUpdate()->firstOrFail();
        SubscriptionServiceType::ready($plan);
        if (!$instance->enabled || $instance->status !== 'ready') throw new \DomainException('سرویس وایرگارد آماده فروش نیست.');
        $existing = $user ? WireGuardPeer::where('instance_id',$instance->id)->where('user_id',$user->id)->lockForUpdate()->count() : 0;
        if ($user) $existing += self::reserved($user->id,$instance->id);
        $limit = $order->payload['subscription_purchase_snapshot']['update']['device_limit']
            ?? TariffConnectionPolicy::effective('wireguard', $plan->tariff_limit, $plan->device_limit);
        $extra = [];
        if (!empty($plan->vpn_countries)) {
            foreach (VpnCountries::ids($plan) as $id) {
                $target = WireGuardInstance::whereKey($id)->lockForUpdate()->firstOrFail();
                $count = $user ? WireGuardPeer::where('instance_id',$id)->where('user_id',$user->id)->count()
                    + (int)DB::table(self::SLOTS)->where(['instance_id'=>$id,'user_id'=>$user->id])->value('slots') : 0;
                $more = max(0,$limit-$count);
                if (!self::check($target,$more)) throw new \DomainException('ظرفیت کافی برای این طرح وایرگارد وجود ندارد.');
                if ($id == $instance->id) $existing = $count;
                elseif ($more) $extra[$id] = $more;
            }
            $order->wg_country_holds = $extra ? json_encode($extra) : null;
        }
        $needed = max(0,$limit - $existing);
        if (!$needed && !$extra) return;
        if (!self::check($instance, $needed)) throw new \DomainException('ظرفیت کافی برای این طرح وایرگارد وجود ندارد.');
        if (!Schema::hasColumn('user_bot_orders','wg_hold_instance')) throw new \DomainException('به‌روزرسانی ظرفیت وایرگارد تکمیل نشده است.');
        $order->wg_hold_instance = $instance->id;
        $order->wg_hold_slots = $needed;
        // Preserve the existing delayed SMS matching grace. This does not
        // extend the customer's payment deadline.
        $order->wg_hold_until = $order->crypto_expires_at ?? $order->card_sms_expires_at?->copy()->addMinutes(UserBotCardPaymentIntentService::SMS_MATCH_KEY_RELEASE_GRACE_MINUTES)
            ?? $order->offer_receipt_deadline ?? now()->addMinutes(30);
    }

    public static function hasHolds(int $instance): bool
    {
        if (!empty(self::extra(true,$instance,true)[$instance])) return true;
        return Schema::hasColumn('user_bot_orders','wg_hold_instance')
            && self::holds()->where('wg_hold_instance', $instance)->lockForUpdate()->first(['id']) !== null;
    }

    // Convert the hold to peer rows in the very same transaction as charging.
    public static function consume(?int $orderId, int $instanceId): void
    {
        if (!$orderId) return;
        $release = ['wg_hold_instance'=>null, 'wg_hold_slots'=>null, 'wg_hold_until'=>null];
        if (Schema::hasColumn('user_bot_orders','wg_country_holds')) $release['wg_country_holds'] = null;
        DB::table('user_bot_orders')->where('id', $orderId)->where('wg_hold_instance', $instanceId)
            ->update($release);
    }
}
