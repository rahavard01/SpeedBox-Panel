<?php

namespace App\Services\UserBot;

use App\Services\{BotAccountMessages, SubscriptionServiceType, TariffConnectionPolicy};
use Illuminate\Support\Facades\DB;

final class BotOrderMessages
{
    public static function receiptDocumentError(array $document): ?string
    {
        // Telegram may omit MIME information or send a generic binary type.
        $mime = strtolower((string) ($document['mime_type'] ?? ''));
        if (in_array($mime, ['', 'application/octet-stream', 'application/pdf'], true) || str_starts_with($mime, 'image/')) {
            return null;
        }

        return '📎 لطفاً تصویر یا فایل PDF رسید پرداخت را ارسال کنید.';
    }

    public static function receiptPrompt(bool $instant): string
    {
        return $instant
            ? "💳 لطفاً مبلغ دقیق اعلام‌شده را واریز کنید.\n\n📎 در صورتی که پرداخت را انجام داده‌اید و هنوز تأیید نشده است، تصویر رسید را ارسال کنید."
            : '📎 لطفاً تصویر رسید پرداخت را ارسال کنید.';
    }

    public static function instantPayment(int $payableToman): string
    {
        // Keep the rial value unformatted so it can be copied into a banking app.
        return "⚡ <b>تأیید آنی پرداخت</b>\n\n"
            . "💵 مبلغ دقیق قابل پرداخت: <code>".($payableToman * 10)."</code> ریال\n\n"
            . "📌 برای کپی مبلغ دقیق، فقط روی عدد بزنید.";
    }

    /** Presentation of the selected tariff; no quoting, locks or order changes. */
    public static function selection(string $key, ?object $account = null, ?string $unknownService = null): array
    {
        [$group, $period] = app(UserBotOrderProcessor::class)->parsePlanKey($key);
        $period = $period === '1m_noexp' ? '1m' : $period;
        $plan = DB::table('panel_plan as tariff')->join('v2_plan as p', 'p.id', '=', 'tariff.v2_plan_id')
            ->where('tariff.tariff_group_id', $group)->where('tariff.plan_key', $period)
            ->first(['p.service_type', 'p.device_limit', 'tariff.device_limit as override']);

        $service = $plan->service_type ?? $account->service_type ?? null;

        return [
            'service' => $service ? SubscriptionServiceType::label($service) : ($unknownService ?? SubscriptionServiceType::label('v2ray')),
            'limit' => $plan ? TariffConnectionPolicy::label(TariffConnectionPolicy::effective(
                $plan->service_type, $plan->override, $plan->device_limit)) : ($account ? BotAccountMessages::limit($account) : ''),
        ];
    }

    public static function fulfilled(string $type, ?object $account, array $result, string $title, bool $volume, ?int $gb = null): string
    {
        if (!$account) {
            return "✅ پرداخت سفارش تأیید شد.\n\nاطلاعات اکانت در حال حاضر در دسترس نیست. لطفاً برای پیگیری با پشتیبانی تماس بگیرید.";
        }
        if ($type === 'buy_account') {
            return BotAccountMessages::created($account, (string) ($result['subscribe_url'] ?? ''));
        }
        if ($type === 'renew_account' || !empty($result['reserved'])) {
            return BotAccountMessages::renewal($account, $result, $title);
        }
        return BotAccountMessages::trafficAdded($account, (int) ($result['traffic_gb'] ?? $gb), $volume,
            $volume ? '📌 تاریخ انقضای اکانت از همین لحظه یک ماه تنظیم شد' : '');
    }

    public static function trafficPrompt(object $account, int|string|null $price, string $notice = '', string $minimum = ''): string
    {
        return BotAccountMessages::lines([
            "➕ <b>خرید ترافیک اضافه</b>\n", BotAccountMessages::identity($account),
            BotAccountMessages::planRow('🧩 طرح فعال', (string) ($account->account_plan_name ?? '')),
            $price !== null ? '💰 قیمت هر گیگ: <b>'.BotAccountMessages::money((int) $price).'</b>' : '',
            $notice !== '' ? "\n".$notice : '', $minimum !== '' ? "\n".e($minimum) : '',
            "\nلطفاً مقدار ترافیک مورد نظر را به گیگ وارد کنید:",
        ]);
    }

    public static function discountLine(array $payload): string
    {
        $discount = UserBotOffers::discount($payload);
        if (!$discount) return '';
        if (!$discount['percent']) return '🏷 جشنواره: <b>'.e($payload['offer_title']).'</b>';
        return ($discount['first'] ? '🎁 ' : '🏷 ').e($discount['title']).': <b>'.$discount['percent'].'</b>';
    }

    public static function managerReceipt(
        string $heading, string $number, ?string $telegram, string $type, array $selection, string $username,
        string $plan, ?int $traffic, int $amount, mixed $time, array $payload = [],
    ): string {
        return BotAccountMessages::lines([
            "🧾 <b>".e($heading)."</b>\n",
            '🔢 شماره سفارش: <b>'.e($number).'</b>',
            '👤 کاربر تلگرام: <b>'.($telegram ? '@'.e($telegram) : '-').'</b>',
            '📦 نوع سفارش: <b>'.e($type).'</b>',
            !empty($selection['store']) ? '' : BotAccountMessages::serviceRow($selection['service']),
            !empty($selection['store']) ? '' : '👤 نام کاربری اکانت:'.($username !== '' ? ' <code>'.$username.'</code>' : ''),
            BotAccountMessages::planRow(!empty($selection['store'])?'🛍 محصول':'🧩 طرح', $plan),
            $traffic ? '📊 ترافیک: <b>'.BotAccountMessages::display((string) $traffic).' گیگابایت</b>'
                : ($selection['limit'] !== '' ? '🔒 محدودیت اتصال: <b>'.$selection['limit'].'</b>' : ''),
            '💰 مبلغ سفارش: <b>'.BotAccountMessages::money($amount).'</b>',
            self::discountLine($payload),
            '🕒 زمان: <b>'.BotAccountMessages::date($time).'</b>',
        ]);
    }
}
