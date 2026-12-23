<?php

namespace App\Services\Growth;

use App\Support\JalaliDateFormatter;

final class PartnerCampaignBot
{
    public static function picker(int $user, string $method): string
    {
        $lines = [];
        try {
            $offers = PartnerCampaigns::offers($user);
            foreach (PartnerCampaigns::AMOUNTS as $amount) {
                $gift = PartnerCampaigns::quote($offers, $amount, $method);
                if ($gift) {
                    $lines[] = self::number($amount).' تومان ← '.self::number($gift).' تومان هدیه';
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return ($lines ? "🎁 شارژ هدیه\n".implode("\n", $lines)."\nهدیه پس از تأیید پرداخت به کیف پول شما اضافه می‌شود\n\n" : '').'مبلغ شارژ کیف پول را انتخاب کنید';
    }

    public static function payment(int $user, int $amount, ?object $order = null, string $method = 'card'): string
    {
        try {
            $gift = $order ? PartnerCampaigns::paymentGift($order, $method) : PartnerCampaigns::quote(PartnerCampaigns::offers($user), $amount, $method);

            return $gift ? '🎁 هدیه '.self::number($gift)." تومان\nمجموع اعتبار ".self::number($amount + $gift).($order?->status === 'paid'
                ? " تومان\n\n" : " تومان\nهدیه پس از تأیید پرداخت به کیف پول شما اضافه می‌شود\n\n") : '';
        } catch (\Throwable $e) {
            report($e);

            return '';
        }
    }

    public static function rewardNotice(string $method, int $amount, int $rank = 0): string
    {
        if ($method === 'league') {
            return "🏆 تبریک!\n\nشما رتبه ".self::number($rank)." را در لیگ نمایندگان کسب کردید.\nمبلغ ".self::number($amount).' تومان به کیف پول شما واریز شد.';
        }
        $label = $method === 'referral' ? 'پاداش معرفی نماینده جدید' : 'هدیه شارژ کیف پول';

        return "🎁 {$label}\n".self::number($amount).' تومان به کیف پول شما اضافه شد';
    }

    private static function number(int $value): string
    {
        return JalaliDateFormatter::persianDigits(number_format($value, 0, '٫', '٬'));
    }
}
