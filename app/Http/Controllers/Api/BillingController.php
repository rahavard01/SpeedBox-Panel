<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TransactionOperator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BillingController extends Controller
{
    private function storeBuyers($rows): array
    {
        $ids=$rows->filter(fn($r)=>str_starts_with((string)$r->type,'store_'))
            ->map(fn($r)=>data_get(is_string($r->meta)?json_decode($r->meta,true):$r->meta,'store_order'))->filter();
        if ($ids->isEmpty()) return [];
        return DB::table('store_orders as o')
            ->leftJoin('user_bot_orders as b','b.id','=','o.bot_order_id')
            ->join('panel_users as p','p.id','=','o.owner_id')
            ->whereIn('o.id',$ids)->select('o.id','p.code','b.payload->store_username as buyer')
            ->get()->mapWithKeys(fn($r)=>[$r->id=>($r->buyer && $r->buyer!=='null' ? $r->buyer : $r->code)])->all();
    }

    /**
     * GET /api/user/transactions
     * فقط تراکنش‌های همان کاربر لاگین‌شده را برمی‌گرداند.
     */
    public function self(Request $request)
    {
        $user = $request->user(); // مدل User روی panel_users مپ شده
        if (!$user) {
            return response()->json([], 401);
        }

        // فقط رکوردهای همین کاربر
        $rows = DB::table('panel_transactions as t')
            ->where('t.panel_user_id', $user->id)
            ->select([
                't.id',
                't.created_at',
                't.type',
                't.direction',          // 'credit' یا 'debit' (گاهی 'in'/'out')
                't.amount',             // decimal → تبدیل می‌کنیم
                't.balance_after',      // decimal → تبدیل می‌کنیم
                't.status',
                't.performed_by_role',
                't.meta',               // JSON: ممکن است usernames داخلش باشد
                't.plan_key_after',
            ])
            ->orderByDesc('t.created_at')
            ->orderByDesc('t.id')
            ->get();

        // قبل از map، تمام user_ids داخل meta را جمع می‌کنیم تا یکجا رزولوشن کنیم
        $allIds = [];
        foreach ($rows as $r) {
            if (!empty($r->meta)) {
                try {
                    $meta = is_string($r->meta) ? json_decode($r->meta, true) : $r->meta;
                    if (is_array($meta)) {
                        // فعلاً فقط user_ids برای انواع غیرکمیسیون
                        if (!empty($meta['user_ids'])) {
                            $ids = $meta['user_ids'];
                            if (!is_array($ids)) $ids = [$ids];
                            foreach ($ids as $idVal) {
                                $idInt = (int) $idVal;
                                if ($idInt > 0) $allIds[] = $idInt;
                            }
                        }
                    }
                } catch (\Throwable $e) { /* ignore */ }
            }
        }
        $allIds = array_values(array_unique($allIds));

        // نقشه‌ی id -> email از جدول v2_user (برای انواع غیرِ کمیسیون)
        $idToUsername = [];
        if (!empty($allIds)) {
            $idToUsername = DB::table('v2_user')
                ->whereIn('id', $allIds)
                ->pluck('email', 'id')
                ->toArray();
        }

        // خروجی مطابق انتظارات فرانت
        app(\App\Services\SubscriptionReservationHistory::class)->attach($rows);
        app(\App\Services\TransactionServiceSnapshot::class)->attach($rows);
        $buyers=$this->storeBuyers($rows);
        $out = $rows->map(function ($r) use ($buyers,$user, $idToUsername) {

            // علامت مبلغ بر اساس جهت تراکنش
            $base = (int) $r->amount;
            $dir  = strtolower((string) $r->direction);
            $signed = (in_array($dir, ['debit','out','minus'], true)) ? -$base : +$base;

            // استخراج meta برای ساخت affected_users
            $affected_users = [];
            $meta = [];
            if (!empty($r->meta)) {
                try {
                    $meta = is_string($r->meta) ? json_decode($r->meta, true) : $r->meta;
                    if (!is_array($meta)) $meta = [];
                } catch (\Throwable $e) {
                    $meta = [];
                }
            }

            $isCampaignReward = in_array($r->type ?? '', ['campaign_reward','league_prize'],true);
            if ($isCampaignReward) {
                $affected_users = filled($user->code) ? [$user->code] : [];
            } elseif (($r->type ?? '') === 'referrer_commission') {
                // ✅ فقط برای کمیسیون معرّف: از کُدِ پنل داخل متا استفاده کن
                $code = $meta['source_user_code'] ?? null;
                if (is_string($code) && $code !== '') {
                    $affected_users = [$code];
                } else {
                    $affected_users = []; // اگر به هر دلیل کد نبود، خالی بگذار
                }
            } else {
                // حالت‌های غیرکمیسیون: مثل قبل از v2_user ایمیل را بر اساس user_ids بساز
                if (!empty($meta['user_ids'])) {
                    $raw = $meta['user_ids'];
                    if (!is_array($raw)) $raw = [$raw];
                    foreach ($raw as $item) {
                        if (is_numeric($item)) {
                            $id = (int) $item;
                            $label = $idToUsername[$id] ?? (string) $id;
                            if ($label !== '') $affected_users[] = $label;
                        } else {
                            $label = (string) $item;
                            if ($label !== '') $affected_users[] = $label;
                        }
                    }
                    $affected_users = array_values(array_unique($affected_users));
                }
            }

            $planMap = [
                'test'      => 'تست',
                '1m'        => 'یک ماهه',
                '1m_noexp'  => 'یک ماهه (بدون انقضا)',
                '3m'        => 'سه ماهه',
                '6m'        => 'شش ماهه',
                '12m'       => 'یک‌ساله',
            ];

            // از ستون یا از متا بخوان (هر کدام موجود بود)
            $planKeyRaw = $r->plan_key_after
                ?? ($meta['plan_key_after'] ?? ($meta['plan_key'] ?? null));

            // فقط برای خرید/تمدید نمایش بده
            $txnType  = strtolower((string)($r->type ?? ''));
            $showPlan = in_array($txnType, [
                'account_purchase','buy_account','purchase',
                'account_extend','extend_account','renew','renewal',
            ], true);

            $planKey   = ($showPlan && $planKeyRaw) ? (string)$planKeyRaw : null;
            $planLabel = $planKey ? ($planMap[$planKey] ?? $planKey) : null;

            // (اختیاری) تاریخ‌های قبل/بعد تمدید اگر در meta ذخیره شده
            $expiredBefore = $meta['expired_before'] ?? null;
            $expiredAfter  = $meta['expired_after']  ?? null;            
            // --- حجم ترافیک خریداری‌شده (برای «X گیگ ترافیک اضافه») ---
            $trafficGb = null;
            // در topup، ما quantity را به صورت "5GB" گذاشته‌ایم
            if (!empty($meta['quantity'])) {
                if (is_string($meta['quantity']) && preg_match('/(\d+)\s*GB/i', $meta['quantity'], $m)) {
                    $trafficGb = (int) $m[1];
                } elseif (is_numeric($meta['quantity'])) {
                    $trafficGb = (int) $meta['quantity'];
                }
            } elseif (isset($meta['gb'])) {
                // فالبک اگر به‌صورت عدد خالی آمده باشد
                $trafficGb = (int) $meta['gb'];
            }    
            
            elseif (isset($meta['volume_gb'])) {
                $trafficGb = (int) $meta['volume_gb'];
            }

            return [
                'id'                => $r->id,
                'created_at'        => $r->created_at,
                'discount_label' => $meta['bot_discount_label'] ?? null,
                'campaign_label' => \App\Services\Growth\Gifts::label((string)$r->type,$meta),
                'type'              => $r->type ?? '-',
                'amount'            => $signed,                          // با علامت
                'signed_amount'     => $signed,                          // برای کارت موبایل صورت‌حساب
                'balance_after'     => (int) $r->balance_after,
                'status'            => $r->status ?? 'unknown',
                'reservation_state' => $r->reservation_history ? end($r->reservation_history)['state'] : null,
                'reservation_history' => $r->reservation_history,
                'performed_by_role' => $this->operatorFor($r, $meta),
                'meta'              => [
                    'operator_source' => $meta['operator_source'] ?? null,
                    'campaign_title' => $meta['campaign_title'] ?? null,
                ],
                'user_code'         => $user->code,                      // برای شارژ کیف پول
                'username'          => !empty($meta['store_order']) ? ($buyers[$meta['store_order']] ?? $user->code) : ($isCampaignReward ? $user->code : $user->email),
                'affected_users'    => !empty($meta['store_order']) ? [$buyers[$meta['store_order']] ?? '—'] : $affected_users,                  // نام کاربری/پنل برای نمایش
                'plan_key'          => $planKey,       // مثل '1m'، '3m'، ...
                'plan_label'        => !empty($meta['store_order']) ? $meta['product'].' - '.(($meta['user_bot_order_code']??null) ?: 'SB-'.$meta['store_order']) : $planLabel,     // مثل «یک ماهه»
                'service_type' => $r->service_type ?? null,
                'account_count' => $r->account_count ?? 1,
                'tariff_group_id'   => $meta['tariff_group_id'] ?? null,
                'tariff_group_name' => $meta['tariff_group_name'] ?? null,                
                'expired_before'    => $expiredBefore, // اختیاری برای تمدید
                'expired_after'     => $expiredAfter,  // اختیاری برای تمدید
                'traffic_gb'        => $trafficGb,
                'crypto_asset'      => $meta['crypto_asset'] ?? ($meta['asset'] ?? null),
                'crypto_network'    => $meta['crypto_network'] ?? ($meta['network'] ?? null),
                'crypto_amount'     => $meta['crypto_amount'] ?? null,
                'crypto_tx_hash'    => $meta['crypto_tx_hash'] ?? ($meta['tx_hash'] ?? null),
                'payment_method'    => $meta['payment_method'] ?? ($meta['method'] ?? null),
            ];
        });

        return response()->json($out);
    }

    public function panelCodes()
    {
        return response()->json(DB::table('panel_users')
            ->whereNotNull('code')
            ->where('code', '<>', '')
            ->pluck('code'));
    }

    public function all(Request $request)
    {
        $panelCode = trim((string)$request->query('panel_code', ''));

        $rows = DB::table('panel_transactions as t')
            ->leftJoin('panel_users as pu', 'pu.id', '=', 't.panel_user_id')
            ->select([
                't.id',
                't.created_at',
                't.type',
                't.direction',
                't.amount',
                't.balance_after',
                't.status',
                't.performed_by_role',
                't.meta',
                't.plan_key_after',
                DB::raw('COALESCE(pu.code, "")  as owner_code'),
                DB::raw('COALESCE(pu.email, "") as owner_email'),
            ])
            ->when($panelCode !== '', function ($q) use ($panelCode) {
                $q->where('pu.code', $panelCode);
            })
            ->orderByDesc('t.created_at')
            ->orderByDesc('t.id')
            ->get();

        $allIds = [];
        foreach ($rows as $r) {
            if (!empty($r->meta)) {
                try {
                    $meta = is_string($r->meta) ? json_decode($r->meta, true) : $r->meta;
                    if (is_array($meta) && !empty($meta['user_ids'])) {
                        $ids = $meta['user_ids'];
                        if (!is_array($ids)) $ids = [$ids];
                        foreach ($ids as $idVal) {
                            $idInt = (int) $idVal;
                            if ($idInt > 0) $allIds[] = $idInt;
                        }
                    }
                } catch (\Throwable $e) {}
            }
        }

        $allIds = array_values(array_unique($allIds));
        $idToUsername = [];

        if (!empty($allIds)) {
            $idToUsername = DB::table('v2_user')
                ->whereIn('id', $allIds)
                ->pluck('email', 'id')
                ->toArray();
        }

        app(\App\Services\SubscriptionReservationHistory::class)->attach($rows);
        app(\App\Services\TransactionServiceSnapshot::class)->attach($rows);
        $buyers=$this->storeBuyers($rows);
        $out = $rows->map(function ($r) use ($buyers,$idToUsername) {
            $base = (int) $r->amount;
            $dir  = strtolower((string) $r->direction);
            $signed = in_array($dir, ['debit','out','minus'], true) ? -$base : +$base;

            $meta = [];
            if (!empty($r->meta)) {
                try {
                    $meta = is_string($r->meta) ? json_decode($r->meta, true) : $r->meta;
                    if (!is_array($meta)) $meta = [];
                } catch (\Throwable $e) {
                    $meta = [];
                }
            }

            $affected_users = [];

            $isCampaignReward = in_array($r->type ?? '', ['campaign_reward','league_prize'],true);
            if ($isCampaignReward) {
                $affected_users = filled($r->owner_code) ? [$r->owner_code] : [];
            } elseif (($r->type ?? '') === 'referrer_commission') {
                $code = $meta['source_user_code'] ?? null;
                if (is_string($code) && $code !== '') {
                    $affected_users = [$code];
                }
            } else {
                if (!empty($meta['user_ids'])) {
                    $raw = $meta['user_ids'];
                    if (!is_array($raw)) $raw = [$raw];

                    foreach ($raw as $item) {
                        if (is_numeric($item)) {
                            $id = (int) $item;
                            $label = $idToUsername[$id] ?? (string) $id;
                            if ($label !== '') $affected_users[] = $label;
                        } else {
                            $label = (string) $item;
                            if ($label !== '') $affected_users[] = $label;
                        }
                    }

                    $affected_users = array_values(array_unique($affected_users));
                }
            }

            $planMap = [
                'test'       => 'تست',
                '1m'         => 'یک ماهه',
                '1m_noexp'   => 'یک ماهه (بدون انقضا)',
                '3m'         => 'سه ماهه',
                '6m'         => 'شش ماهه',
                '12m'        => 'یک‌ساله',
                'gig'        => 'گیگ',
                'volume_gig' => 'حجمی',
            ];

            $planKeyRaw = $r->plan_key_after
                ?? ($meta['plan_key_after'] ?? ($meta['plan_key'] ?? null));

            if (is_string($planKeyRaw) && preg_match('/^\d+_(.+)$/', $planKeyRaw, $m)) {
                $planKeyRaw = $m[1];
            }

            $txnType  = strtolower((string)($r->type ?? ''));
            $showPlan = in_array($txnType, [
                'account_purchase','buy_account','purchase',
                'account_extend','extend_account','renew','renewal',
            ], true);

            $planKey   = ($showPlan && $planKeyRaw) ? (string)$planKeyRaw : null;
            $planLabel = $planKey ? ($planMap[$planKey] ?? $planKey) : null;

            $trafficGb = null;
            if (!empty($meta['quantity'])) {
                if (is_string($meta['quantity']) && preg_match('/(\d+)\s*GB/i', $meta['quantity'], $m)) {
                    $trafficGb = (int) $m[1];
                } elseif (is_numeric($meta['quantity'])) {
                    $trafficGb = (int) $meta['quantity'];
                }
            } elseif (isset($meta['gb'])) {
                $trafficGb = (int) $meta['gb'];
            } elseif (isset($meta['volume_gb'])) {
                $trafficGb = (int) $meta['volume_gb'];
            }

            $operator = $this->operatorFor($r, $meta);

            return [
                'id'                => $r->id,
                'created_at'        => $r->created_at,
                'discount_label' => $meta['bot_discount_label'] ?? null,
                'campaign_label' => \App\Services\Growth\Gifts::label((string)$r->type,$meta),
                'type'              => $r->type ?? '-',
                'amount'            => $signed,
                'direction'         => $r->direction,
                'signed_amount'     => $signed,
                'balance_after'     => (int) $r->balance_after,
                'status'            => $r->status ?? 'unknown',
                'reservation_state' => $r->reservation_history ? end($r->reservation_history)['state'] : null,
                'reservation_history' => $r->reservation_history,
                'performed_by_role' => $operator,
                'operator'          => $operator,
                'meta'              => $meta,
                'user_code'         => $r->owner_code ?? '',
                'username'          => !empty($meta['store_order']) ? ($buyers[$meta['store_order']] ?? $r->owner_code) : ($isCampaignReward ? $r->owner_code : $r->owner_email),
                'affected_users'    => !empty($meta['store_order']) ? [$buyers[$meta['store_order']] ?? '—'] : $affected_users,
                'plan_key'          => $planKey,
                'plan_label'        => !empty($meta['store_order']) ? $meta['product'].' - '.(($meta['user_bot_order_code']??null) ?: 'SB-'.$meta['store_order']) : $planLabel,
                'service_type' => $r->service_type ?? null,
                'account_count' => $r->account_count ?? 1,
                'tariff_group_id'   => $meta['tariff_group_id'] ?? null,
                'tariff_group_name' => $meta['tariff_group_name'] ?? null,
                'expired_before'    => $meta['expired_before'] ?? null,
                'expired_after'     => $meta['expired_after'] ?? null,
                'traffic_gb'        => $trafficGb,
                'crypto_asset'      => $meta['crypto_asset'] ?? ($meta['asset'] ?? null),
                'crypto_network'    => $meta['crypto_network'] ?? ($meta['network'] ?? null),
                'crypto_amount'     => $meta['crypto_amount'] ?? null,
                'crypto_tx_hash'    => $meta['crypto_tx_hash'] ?? ($meta['tx_hash'] ?? null),
                'payment_method'    => $meta['payment_method'] ?? ($meta['method'] ?? null),
            ];
        });

        return response()->json($out);
    }

    private function operatorFor(object $transaction, array $meta): int|string
    {
        $role = TransactionOperator::displayRole($transaction->performed_by_role ?? null, $meta);

        return $role === 'unknown' && ($transaction->type ?? '') === 'campaign_reward' ? 'system' : $role;
    }
}

