<?php

namespace App\Services\Growth;

use App\Models\{UserBotSession, UserBotSetting};
use App\Services\UserBot\{BotUsername, UserBotOffers};
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{DB, Schema};

final class FirstPurchase
{
    public const TITLE = 'تخفیف اولین خرید';

    public static function ready(): bool
    {
        return Schema::hasColumn('user_bot_orders', 'first_campaign_id');
    }

    public static function validate(UserBotSetting $bot, array $rules): void
    {
        abort_unless(self::ready(), 422, 'ابتدا پایگاه داده را به‌روزرسانی کنید');
        $keys = app(UserBotOffers::class)->plans($bot)->pluck('plan_key')->all();
        abort_unless($keys, 422, 'ابتدا یک تعرفه خرید را در ربات فعال کنید');
        if ($rules['tariff_scope'] === 'all') return;
        $selected = $rules['plan_keys'];
        abort_unless($selected && ($rules['tariff_scope'] !== 'single' || count($selected) === 1),
            422, 'تعرفه مورد نظر را انتخاب کنید');
        abort_if(array_diff($selected, $keys), 422, 'یکی از تعرفه‌های انتخابی دیگر فعال نیست');
    }

    private static function valid(Builder $orders): Builder
    {
        foreach (['refunded', 'reservation_cancelled'] as $key) {
            $orders->where(fn ($q) => $q->whereNull("payload->$key")->orWhere("payload->$key", false));
        }
        return $orders;
    }

    private static function liveOrders(Builder $orders): Builder
    {
        return self::valid($orders)->where(fn ($q) => $q
            ->where(fn ($paid) => $paid->where('status', 'done')->whereNotNull('payment_confirmed_at'))
            ->orWhere(fn ($open) => BotUsername::open($open))
            ->orWhere('status', 'crypto_checking'));
    }

    public static function eligible(UserBotSetting $bot, UserBotSession $session): ?array
    {
        $chat = (string) $session->telegram_chat_id;
        if (!$session->id || $session->setting_id != $bot->id || (int)$chat < 1 ||
            $chat !== (string) $session->telegram_user_id || !Campaigns::available($bot) || !self::ready()) return null;
        $now = time();
        $event = Campaigns::owned($bot)->where('active', true)->where('rules->kind', 'first_purchase')
            ->where('starts', '<=', $now)->where('ends', '>', $now)->whereNull('rules->removed_at')->first();
        if (!$event) return null;

        $history = DB::table('user_bot_orders')->where('setting_id', $bot->id)
            ->where('order_type', 'buy_account')->where('amount', '>', 0)
            ->where(fn ($q) => $q->whereNull('plan_key')->orWhere('plan_key', 'not like', '%test'))
            ->where(fn ($q) => $q->where('session_id', $session->id)
                ->orWhere(fn ($lost) => $lost->whereNull('session_id')
                    ->whereIn('payload->telegram_chat_id', [$chat, (int)$chat])));
        if (self::liveOrders($history)->exists()) return null;
        return ['id' => (int)$event->id] + Campaigns::rules($event);
    }

    public static function applies(array $event, string $key): bool
    {
        return $event['tariff_scope'] === 'all' || in_array($key, $event['plan_keys'], true);
    }

    public static function greeting(UserBotSetting $bot, UserBotSession $session, $plans): string
    {
        $event = self::eligible($bot, $session);
        if (!$event || !$plans->contains(fn ($plan) => self::applies($event, $plan->plan_key)
            && app(UserBotOffers::class)->eligible($bot, $plan))) return '';
        $percent = \App\Support\JalaliDateFormatter::persianDigits((string)$event['percent']);
        $scope = $event['tariff_scope'] === 'all' ? '' : ' روی تعرفه‌های منتخب';
        return "🎁 <b>{$percent}٪ تخفیف اولین خرید{$scope}</b>\n\n";
    }

    public static function orders(Builder $campaigns): Builder
    {
        return DB::table('user_bot_orders')->whereNotNull('first_campaign_id')
            ->whereIn('first_campaign_id', $campaigns->where('rules->kind', 'first_purchase')->select('id'));
    }

    public static function report(Builder $orders, ?string $from = null, ?string $until = null): array
    {
        $query = self::liveOrders($orders);
        if ($from !== null) {
            $query->whereRaw("CASE WHEN status = 'done' THEN payment_confirmed_at ELSE created_at END >= ?", [$from])
                ->whereRaw("CASE WHEN status = 'done' THEN payment_confirmed_at ELSE created_at END < ?", [$until]);
        }
        $rows = $query->groupBy('first_campaign_id')->selectRaw("first_campaign_id,
            SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) first_sales,
            SUM(CASE WHEN status <> 'done' THEN 1 ELSE 0 END) first_pending,
            SUM(CASE WHEN status = 'done' THEN first_base_amount ELSE 0 END) first_gross,
            SUM(CASE WHEN status = 'done' THEN amount ELSE 0 END) first_net")->get();
        $result = [];
        foreach ($rows as $row) {
            $id = $row->first_campaign_id;
            unset($row->first_campaign_id);
            $row->first_discount = $row->first_gross - $row->first_net;
            $result[$id] = array_map('intval', (array)$row);
        }
        return $result;
    }
}
