<?php

namespace App\Services\UserBot;

use App\Services\TariffConnectionPolicy;

class UserBotKeyboard
{
    public static function guest(bool $activeUsersOnly, bool $isVolumePartner = false): array
    {
        if ($activeUsersOnly) {
            return self::reply([
                ['🔐 ورود'],
                ['❓ سوالات متداول'],
                ['💬 پشتیبانی'],
            ]);
        }

        if ($isVolumePartner) {
            return self::reply([
                ['🛒 خرید اکانت'],
                ['➕ خرید ترافیک'],
                ['👤 مشاهده اطلاعات کاربری'],
                ['📘 راهنمای اتصال'],
                ['❓ سوالات متداول'],
                ['🔐 ورود', '💬 پشتیبانی'],
            ]);
        }

        return self::reply([
            ['🛒 خرید اکانت', '🔄 تمدید اکانت'],
            ['➕ خرید ترافیک'],
            ['👤 مشاهده اطلاعات کاربری'],
            ['📘 راهنمای اتصال'],
            ['❓ سوالات متداول'],
            ['🔐 ورود', '💬 پشتیبانی'],
        ]);
    }

    public static function user(bool $isVolumePartner = false, bool $hasPeriodicReset = true): array
    {
        if ($isVolumePartner) {
            return self::reply([
                ['🛒 خرید اکانت'],
                ['➕ خرید ترافیک'],
                ['👤 مشاهده اطلاعات کاربری'],
                ['📘 راهنمای اتصال'],
                ['❓ سوالات متداول'],
                ['🚪 خروج', '💬 پشتیبانی'],
            ]);
        }

        return self::reply([
            ['🛒 خرید اکانت', '🔄 تمدید اکانت'],
            ...($hasPeriodicReset ? [['➕ خرید ترافیک']] : []),
            ['👤 مشاهده اطلاعات کاربری'],
            ['📘 راهنمای اتصال'],
            ['❓ سوالات متداول'],
            ['🚪 خروج', '💬 پشتیبانی'],
        ]);
    }

    public static function manager(): array
    {
        return self::reply([
            ['🧾 رسیدهای بررسی ‌نشده'],
            [UserBotFinanceReport::MENU],
            ['📣 ارسال پیام گروهی'],
            ['🚪 خروج'],
        ]);
    }

    public static function back(): array
    {
        return self::reply([
            ['⬅️ بازگشت'],
        ]);
    }

    public static function offerCode(): array
    {
        return self::reply([
            ['کد تخفیف ندارم'],
            ['⬅️ بازگشت'],
        ]);
    }

    public static function plans(array $plans): array
    {
        $showLimits = self::showPlanLimits($plans);
        $rows = array_map(fn (array $plan) => [TariffConnectionPolicy::displayLabel(self::durationButton($plan, $showLimits))], array_values($plans));
        $rows[] = ['⬅️ بازگشت'];
        return self::reply($rows);
    }

    public static function selectedPlan(array $plans, string $text): ?array
    {
        $text = TariffConnectionPolicy::withoutDirection($text);
        // Accept a tariff button sent by the previous release before the bot was updated.
        $text = preg_replace('/ · ویژه [۰-۹٬]+ تومان$/u', ' «جشنواره»', $text);
        $showLimits = self::showPlanLimits($plans);
        $matches = array_values(array_filter($plans, fn (array $plan) => in_array($text, [
            self::durationButton($plan, $showLimits), self::planButton($plan, $showLimits), self::planButton($plan, false),
        ], true)));
        return count($matches) === 1 ? $matches[0] : null;
    }

    private static function durationButton(array $plan, bool $showLimit): string
    {
        $key = (string) ($plan['plan_key'] ?? '');
        $duration = \App\Services\PurchasePlanDuration::label([$key]) ?? (string) ($plan['title'] ?? '');
        $price = \App\Support\JalaliDateFormatter::persianDigits(str_replace(',', '٬', number_format((int) ($plan['price'] ?? 0))));
        $unit = str_ends_with($key, 'volume_gig') ? 'هر گیگ ' : '';
        $limit = $showLimit && array_key_exists('connection_limit', $plan)
            ? ' / '.TariffConnectionPolicy::label($plan['connection_limit']) : '';
        $regular = '📅 '.$duration.$limit.' - '.$unit.$price.' تومان';
        $percent = $plan['discount_percent'] ?? $plan['first_percent'] ?? null;
        if ($percent) {
            return $regular.' «'.\App\Support\JalaliDateFormatter::persianDigits((string) $percent).'٪ تخفیف»';
        }
        return $regular.(!empty($plan['has_offer']) || !empty($plan['offer_price']) ? ' «جشنواره»' : '');
    }

    private static function showPlanLimits(array $plans): bool
    {
        $limits = array_column($plans, 'connection_limit', 'plan_key');
        return TariffConnectionPolicy::commonLabel($limits, array_column($plans, 'plan_key')) === null;
    }

    private static function planButton(array $plan, bool $showLimit): string
    {
        $price = number_format((int) ($plan['price'] ?? 0));
        $key = (string) ($plan['plan_key'] ?? '');
        $unit = $key === 'volume_gig' || str_ends_with($key, '_volume_gig') ? 'هر گیگ ' : '';
        $limit = $showLimit && array_key_exists('connection_limit', $plan)
            ? ' / ' . TariffConnectionPolicy::label($plan['connection_limit']) : '';
        return '🧾 ' . $plan['title'] . $limit . ' - ' . $unit . $price . ' تومان';
    }

    public static function planGroups(array $groups): array
    {
        $rows = [];

        foreach ($groups as $group) {
            $rows[] = ['📁 ' . TariffConnectionPolicy::displayLabel($group)];
        }

        $rows[] = ['⬅️ بازگشت'];

        return self::reply($rows);
    }

    public static function approveReject(int $orderId): array
    {
        return [
            'inline_keyboard' => [
                [
                    [
                        'text' => "✅ تایید",
                        'callback_data' => "userbot_approve:{$orderId}",
                    ],
                    [
                        'text' => "❌ رد",
                        'callback_data' => "userbot_reject:{$orderId}",
                    ],
                ],
            ],
        ];
    }

    public static function smsRetryOrder(
        int $orderId
    ): array {
        return [
            'inline_keyboard' => [
                [
                    [
                        'text' =>
                            '🔁 تأیید مجدد سفارش',

                        'callback_data' =>
                            "userbot_sms_retry:{$orderId}",
                    ],
                ],
            ],
        ];
    }

    public static function paymentMethods(bool $cardEnabled, bool $cryptoEnabled): array
    {
        $rows = [];

        if ($cardEnabled) {
            $rows[] = ['💳 کارت به کارت'];
        }

        if ($cryptoEnabled) {
            $rows[] = ['💲 ارز دیجیتال'];
        }

        $rows[] = ['⬅️ بازگشت'];

        return self::reply($rows);
    }

    public static function cryptoOptions(array $options): array
    {
        $rows = [];

        foreach ($options as $option) {
            $asset = is_array($option) ? ($option['asset'] ?? '') : ($option->asset ?? '');
            $network = is_array($option) ? ($option['network'] ?? '') : ($option->network ?? '');

            if ($asset && $network) {
                $rows[] = ["💲 {$asset} - {$network}"];
            }
        }

        $rows[] = ['⬅️ بازگشت'];

        return self::reply($rows);
    }

    public static function cryptoOrderActions(int $orderId): array
    {
        return [
            'inline_keyboard' => [
                [
                    [
                        'text' => '✅ پرداخت کردم',
                        'callback_data' => 'userbot_crypto_paid:' . $orderId,
                    ],
                ],
                [
                    [
                        'text' => '❌ لغو سفارش',
                        'callback_data' => 'userbot_crypto_cancel:' . $orderId,
                    ],
                ],
            ],
        ];
    }

    public static function faqMenu(): array
    {
        return ['inline_keyboard' => app(GlobalUserBotFaq::class)->active()->map(fn ($item) => [[
            'text' => $item->question,
            'callback_data' => 'userbot_faq:item_'.$item->id,
        ]])->all()];
    }

    public static function faqBack(): array
    {
        return [
            'inline_keyboard' => [
                [[
                    'text' => '⬅️ بازگشت به سوالات متداول',
                    'callback_data' => 'userbot_faq:menu',
                ]],
            ],
        ];
    }

    public static function support(string $username): array
    {
        return [
            'inline_keyboard' => [
                [
                    [
                        'text' => '💬 ورود به چت پشتیبانی',
                        'url' => 'https://t.me/' . ltrim($username, '@'),
                    ],
                ],
            ],
        ];
    }

    private const HELP_PLATFORM_LABELS = [
        'ios' => '📱 iOS', 'android' => '🤖 Android', 'windows' => '🖥 Windows',
        'android_tv' => '📺 Android TV', 'macos' => '💻 macOS', 'linux' => '🐧 Linux', 'ps5' => '🎮 PlayStation 5',
    ];

    public static function helpServices(array $services): array
    {
        return self::reply([...array_chunk(array_column($services, 'label'), 2), ['⬅️ بازگشت']]);
    }

    public static function helpPlatforms(array $guides): array
    {
        return self::reply([...array_chunk(array_values(array_intersect_key(self::HELP_PLATFORM_LABELS, $guides)), 2), ['⬅️ بازگشت']]);
    }

    public static function helpPlatform(string $label): ?string
    {
        return array_search($label, self::HELP_PLATFORM_LABELS, true) ?: null;
    }

    public static function forSession(\App\Models\UserBotSession $session, \App\Models\UserBotSetting $setting): array
    {
        if (\Illuminate\Support\Facades\Schema::hasTable('user_bot_accounts')) {
            return (new BotAccounts($setting, $session))->home();
        }
        $snapshot = $session->account_snapshot ?: [];
        return self::user(app(\App\Services\AccountTariffResolver::class)->isVolume((object) $snapshot),
            app(AccountTrafficResetPolicy::class)->hasPeriodicReset($snapshot));
    }

    public static function reply(array $rows): array
    {
        if (app(GlobalUserBotFaq::class)->active()->isEmpty()) {
            $rows = array_values(array_filter(array_map(fn ($row) => array_values(array_filter($row, fn ($text) => $text !== '❓ سوالات متداول')), $rows)));
        }

        return [
            'keyboard' => $rows,
            'resize_keyboard' => true,
            'one_time_keyboard' => false,
            'selective' => false,
        ];
    }

    public static function forceChannelJoin(string $channel): array
    {
        $username = ltrim($channel, '@');

        return [
            'inline_keyboard' => [
                [
                    [
                        'text' => '📢 عضویت در کانال',
                        'url' => 'https://t.me/' . $username,
                    ],
                ],
                [
                    [
                        'text' => '✅ عضو شدم',
                        'callback_data' => 'userbot_check_join',
                    ],
                ],
            ],
        ];
    }

    public static function cryptoRetryOrder(int $orderId): array
    {
        return [
            'inline_keyboard' => [
                [
                    [
                        'text' => '✅ تایید مجدد سفارش',
                        'callback_data' => 'userbot_crypto_retry:' . $orderId,
                    ],
                ],
            ],
        ];
    }    

}
