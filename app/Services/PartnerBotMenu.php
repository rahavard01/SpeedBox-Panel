<?php

namespace App\Services;

use App\Models\User;
use App\Services\Store\PartnerShop;
use App\Services\UserBot\BotUsername;

final class PartnerBotMenu
{
    public static function build(bool $loggedIn, ?User $user = null): array
    {
        if (!$loggedIn) {
            return [
                'keyboard' => [
                    [ ['text' => '🔐 ورود'] ],
                ],
                'resize_keyboard'   => true,
                'one_time_keyboard' => false,
                'is_persistent'     => true,
            ];
        }

        $role = (int)($user->role ?? 2);
        $isAdmin = $role === 1;
        $partnerPlanType = $user->partner_plan_type ?? 'time';
        $isVolumePartner = !$isAdmin && $partnerPlanType === 'volume';

        if ($isAdmin) {
            $keyboard = [
                [ ['text' => '🛒 خرید اکانت جدید'] ],
                [ ['text' => '🔁 تمدید اکانت'], ['text' => '➕ خرید ترافیک'] ],
                [ ['text' => '👤 اطلاعات کاربر'], ['text' => BotUsername::EDIT] ],
                [ ['text' => '🧾 رسیدهای بررسی‌ نشده'] ],
                [ ['text' => '📣 ارسال پیام گروهی'] ],
                [ ['text' => '🚪 خروج'] ],
            ];
        } elseif ($isVolumePartner) {
            $keyboard = [
                [ ['text' => '🛒 خرید اکانت جدید'] ],
                [ ['text' => '➕ خرید ترافیک'] ],
                [ ['text' => '👤 اطلاعات کاربر'], ['text' => BotUsername::EDIT] ],
                [ ['text' => '💰 اعتبار کیف پول'], ['text' => '💳 شارژ کیف پول'] ],
                [ ['text' => '🚪 خروج'] ],
            ];
        } else {
            $keyboard = [
                [ ['text' => '🛒 خرید اکانت جدید'] ],
                [ ['text' => '🔁 تمدید اکانت'], ['text' => '➕ خرید ترافیک اضافه'] ],
                [ ['text' => '👤 اطلاعات کاربر'], ['text' => BotUsername::EDIT] ],
                [ ['text' => '💰 اعتبار کیف پول'], ['text' => '💳 شارژ کیف پول'] ],
                [ ['text' => '🚪 خروج'] ],
            ];
        }

        if ($user && PartnerShop::visible($user)) {
            array_splice($keyboard,3,0,[[['text'=>PartnerShop::MENU]]]);
        }
        return [
            'keyboard' => $keyboard,
            'resize_keyboard'   => true,
            'one_time_keyboard' => false,
            'is_persistent'     => true,
        ];
    }
}
