<?php

namespace App\Services\UserBot;

use App\Models\UserBotOrder;
use App\Services\PanelAccountActionService;
use Illuminate\Support\Facades\DB;

class UserBotOrderProcessor
{
    public function approve(UserBotOrder $order): array
    {
        return DB::transaction(function () use ($order) {
            $order = UserBotOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status === 'done') return $order->payload['subscription_result'] ?? ['ok' => true, 'type' => $order->order_type, 'email' => $order->account_email];
            if ($order->target_user_id && !DB::table('v2_user')->where('id', $order->target_user_id)
                ->where('email', $order->account_email)->lockForUpdate()->first()) {
                return ['ok' => false, 'message' => 'مشخصات اکانت سفارش تغییر کرده است.'];
            }
            $result = match ($order->order_type) {
                'store' => \App\Services\Store\Store::fulfill($order),
                'buy_traffic' => $this->approveBuyTraffic($order),
                'renew_account' => $this->approveRenewAccount($order),
                default => $this->approveBuyAccount($order),
            };
            if (!empty($result['ok'])) {
                $this->recordDiscount($order);
                $order->update(['payload' => array_merge($order->payload ?: [], ['subscription_result' => $result])]);
            }
            return $result;
        }, 3);
    }

    private function recordDiscount(UserBotOrder $order): void
    {
        $id = $order->payload['transaction_id'] ?? null;
        if (!$id || !in_array($order->order_type, ['buy_account', 'renew_account'], true)) return;
        $discount = UserBotOffers::discount($order->payload);
        if (!$discount) return;

        $transaction = DB::table('panel_transactions')->where('id', $id);
        $meta = json_decode($transaction->lockForUpdate()->value('meta') ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        $meta['bot_discount_label'] = $discount['title'].($discount['percent'] ? ' ('.$discount['percent'].')' : '');
        $transaction->update(['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    private function approveBuyAccount(UserBotOrder $order): array
    {
        [$setting, $owner] = $this->resolveOwner($order);
        if (!$setting || !$owner) {
            return ['ok' => false, 'message' => 'صاحب ربات پیدا نشد'];
        }

        [$tariffGroupId, $planKey] = $this->parsePlanKey((string) $order->plan_key);

        $name = null;
        if ($order->requested_email) {
            [$name, $domain] = explode('@', $order->requested_email, 2);
            if ($domain !== strtolower(trim($owner->code)).'.com') {
                return ['ok' => false, 'message' => 'کد پنل سفارش تغییر کرده است.'];
            }
        }
        $result = app(PanelAccountActionService::class)->createAccountForPanelUser(
            $owner,
            $planKey,
            1,
            $tariffGroupId,
            $order->traffic_gb ? (int) $order->traffic_gb : null,
            false,
            'telegram_bot',
            $name,
            $order->id
        );

        if (empty($result['ok'])) {
            return $result;
        }

        $created = $result['created'][0] ?? null;
        if (!$created) {
            return ['ok' => false, 'message' => 'اکانت ساخته نشد'];
        }

        $subUrl = $this->makeSubscribeUrl((string) ($created['token'] ?? ''));
        if (\Illuminate\Support\Facades\Schema::hasTable('user_bot_accounts')) {
            $buyer = \App\Models\UserBotSession::where('setting_id', $order->setting_id)->lockForUpdate()->find($order->session_id);
            if ($buyer && $buyer->state !== 'manager') {
                (new BotAccounts(\App\Models\UserBotSetting::findOrFail($order->setting_id), $buyer))->save($created['id'], $subUrl);
            }
            $order->target_user_id = $created['id'];
        }

        $order->update([
            'status' => 'done',
            'approved_at' => now(),
            'card_sms_match_key' => null,
            'payload' => array_merge($order->payload ?: [], [
                'created_user' => $created,
                'subscribe_url' => $subUrl,
                'transaction_id' => $result['transaction_id'] ?? null,
            ]),
        ]);

        return [
            'ok' => true,
            'type' => 'buy_account',
            'email' => $created['email'] ?? '',
            'subscribe_url' => $subUrl,
        ];
    }

    private function approveRenewAccount(UserBotOrder $order): array
    {
        [$setting, $owner] = $this->resolveOwner($order);
        if (!$setting || !$owner) {
            return ['ok' => false, 'message' => 'صاحب ربات پیدا نشد'];
        }

        [$tariffGroupId, $planKey] = $this->parsePlanKey((string) $order->plan_key);

        $actions = app(PanelAccountActionService::class);
        $snapshot = $order->payload['subscription_purchase_snapshot'] ?? null;
        if ($planKey === 'volume_gig') {
            $gift = DB::table('v2_user')->find($order->target_user_id);
            if (!$gift || !\App\Services\Growth\Gifts::isTrial($gift) || !$snapshot ||
                !app(\App\Services\AccountTariffResolver::class)->isVolume($gift) ||
                (int) $snapshot['quantity'] !== (int) $order->traffic_gb) {
                return ['ok' => false, 'message' => 'طرح تمدید هدیه تغییر کرده است.'];
            }
            $result = $actions->topupTrafficForPanelUser(
                $owner, (string) $order->account_email, (int) $order->traffic_gb, $tariffGroupId,
                'telegram_bot', true, (int) $order->id, $snapshot
            );
        } else {
            $result = $actions->renewAccountForPanelUser(
                $owner, (string) $order->account_email, $planKey, $tariffGroupId,
                'telegram_bot', (int) $order->id, $snapshot
            );
        }

        if (empty($result['ok'])) {
            return $result;
        }

        $order->update([
            'status' => 'done',
            'approved_at' => now(),
            'card_sms_match_key' => null,
            'payload' => array_merge($order->payload ?: [], [
                'new_expired_at' => $result['expired_at'] ?? null,
                'reserved' => $result['reserved'] ?? false,
                'reservation' => $result['reservation'] ?? null,
                'transaction_id' => $result['transaction_id'] ?? null,
            ]),
        ]);

        return [
            'ok' => true,
            'type' => 'renew_account',
            'email' => $result['email'] ?? $order->account_email,
            'plan_title' => $order->payload['selected_plan']['title'] ?? $planKey,
            'new_expired_at' => $result['expired_at'] ?? null,
                'reserved' => $result['reserved'] ?? false,
                'reservation' => $result['reservation'] ?? null,
        ];
    }

    private function approveBuyTraffic(UserBotOrder $order): array
    {
        [$setting, $owner] = $this->resolveOwner($order);
        if (!$setting || !$owner) {
            return ['ok' => false, 'message' => 'صاحب ربات پیدا نشد'];
        }

        $account = DB::table('v2_user')
            ->whereRaw('LOWER(`email`) = ?', [strtolower(trim((string) $order->account_email))])
            ->first();

        if (!$account || (empty($order->payload['subscription_purchase_snapshot']) && !app(UserBotTrafficPricing::class)->matchesAccount($account, (string) $order->plan_key))) {
            return [
                'ok' => false,
                'message' => 'طرح اکانت با تعرفه سفارش مطابقت ندارد؛ سفارش باید بررسی شود',
            ];
        }

        [$tariffGroupId] = $this->parsePlanKey((string) $order->plan_key);

        $result = app(PanelAccountActionService::class)->topupTrafficForPanelUser(
            $owner,
            (string) $order->account_email,
            (int) $order->traffic_gb,
            $tariffGroupId,
            'telegram_bot',
            true,
            (int) $order->id,
            $order->payload['subscription_purchase_snapshot'] ?? null
        );

        if (empty($result['ok'])) {
            return $result;
        }

        $v2User = DB::table('v2_user')
            ->whereRaw('LOWER(`email`) = ?', [
                strtolower(trim((string) $order->account_email))
            ])
            ->first();

        $trafficRemainingBytes = null;

        if ($v2User) {
            $trafficRemainingBytes = max(
                0,
                (int) ($v2User->transfer_enable ?? 0) - ((int) ($v2User->u ?? 0) + (int) ($v2User->d ?? 0))
            );
        }

        $order->update([
            'status' => 'done',
            'approved_at' => now(),
            'card_sms_match_key' => null,
            'payload' => array_merge($order->payload ?: [], [
                'transaction_id' => $result['transaction_id'] ?? null,
                'd_after' => $result['d_after'] ?? null,
                'new_expired_at' => $result['expired_at'] ?? null,
                'reserved' => $result['reserved'] ?? false,
                'reservation' => $result['reservation'] ?? null,
            ]),
        ]);

        return [
            'ok' => true,
            'type' => 'buy_traffic',
            'email' => $result['email'] ?? $order->account_email,
            'traffic_gb' => $result['traffic_gb'] ?? $order->traffic_gb,
            'new_expired_at' => $result['expired_at'] ?? null,
                'reserved' => $result['reserved'] ?? false,
                'reservation' => $result['reservation'] ?? null,
            'traffic_remaining_bytes' => $trafficRemainingBytes,
        ];
    }

    private function resolveOwner(UserBotOrder $order): array
    {
        $setting = DB::table('user_bot_settings')
            ->where('id', $order->setting_id)
            ->first();

        if (!$setting) return [null, null];

        $owner = DB::table('panel_users')
            ->where('id', $setting->owner_id)
            ->first();

        if (!$owner) return [$setting, null];

        if ((string) ($setting->owner_type ?? '') === 'admin') {
            $owner->role = 1;
        }

        return [$setting, $owner];
    }

    public function parsePlanKey(string $raw): array
    {
        if (preg_match('/^(\d+)_(.+)$/', $raw, $m)) {
            return [(int) $m[1], (string) $m[2]];
        }

        $planKey = trim($raw);
        $groupType = $planKey === 'volume_gig' ? 'volume' : 'time';

        $defaultGroupId = (int) DB::table('panel_tariff_groups')
            ->where('group_type', $groupType)
            ->where('is_default', 1)
            ->where('enable', 1)
            ->value('id');

        if (!$defaultGroupId) {
            $defaultGroupId = (int) DB::table('panel_tariff_groups')
                ->where('group_type', $groupType)
                ->where('enable', 1)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->value('id');
        }

        return [$defaultGroupId, $planKey];
    }

    private function makeSubscribeUrl(string $token): string
    {
        if ($token === '') return '';

        return \App\Utils\Helper::getSubscribeUrl($token);
    }
}
