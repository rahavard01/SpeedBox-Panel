<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Growth\{ContestBot, FriendContest, GiftBot, WheelBot};
use App\Services\Store\StoreBot;
use App\Services\UserBot\{BotAccountMenu, BotAccounts, BotUsername};
use Illuminate\Support\Facades\{Cache, Schema};
use App\Models\UserBotSession;
use App\Services\BotAccountMessages;
use App\Models\UserBotSetting;
use App\Services\UserBot\UserBotKeyboard;
use App\Services\UserBot\UserBotConnectionGuides;
use App\Services\UserBot\BotOrderMessages;
use App\Services\UserBot\UserBotPlanGroups;
use App\Services\UserBot\UserBotTelegram;
use App\Services\TelegramBroadcast\BroadcastQueue;
use Illuminate\Http\Request;
use App\Services\UserBot\UserBotAccountResolver;
use App\Models\UserBotPlan;
use App\Models\UserBotOrder;
use App\Services\UserBot\UserBotCardOrderApprovalService;
use App\Services\UserBot\UserBotFinanceReport;
use App\Services\UserBot\UserBotOrderDeliveryService;
use App\Services\UserBot\UserBotCardPaymentIntentService;
use App\Services\UserBot\UserBotOfferChanged;
use App\Services\UserBot\UserBotOffers;
use App\Services\Growth\FirstPurchase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Services\TariffConnectionPolicy;
use App\Services\UserBot\UserBotOrderProcessor;
use App\Services\CryptoRateService;
use App\Services\UserBotCryptoOrderVerifier;
use App\Models\CryptoPaymentOption;
use App\Support\JalaliDateFormatter;

class UserBotWebhookController extends Controller
{
    public function handle(Request $request, string $ownerType, int $ownerId, string $secret)
    {
        $setting = UserBotSetting::where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('webhook_secret', $secret)
            ->first();

        if (!$setting || !$setting->is_enabled || !$setting->bot_token) {
            return response()->json(['ok' => true]);
        }

        $message = $request->input('message');
        $callbackQuery = $request->input('callback_query');

        if (!$message && !$callbackQuery) {
            return response()->json(['ok' => true]);
        }

        if ($callbackQuery) {
            $message = data_get($callbackQuery, 'message');
        }

        $chatId = data_get($message, 'chat.id');
        $telegramUserId = data_get($callbackQuery ?: $message, 'from.id');
        $telegramUsername = data_get($callbackQuery ?: $message, 'from.username');
        $text = trim((string) data_get($message, 'text', ''));

        if ($callbackQuery) {
            $text = trim((string) data_get($callbackQuery, 'data', ''));
        }
        $callbackQueryId = $callbackQuery ? data_get($callbackQuery, 'id') : null;
        $callbackMessageId = $callbackQuery ? data_get($message, 'message_id') : null;        
        $photo = data_get($message, 'photo');
        $document = data_get($message, 'document');

        if (!$chatId) {
            return response()->json(['ok' => true]);
        }

        if ((int) $chatId < 0 || data_get($message, 'chat.type', 'private') !== 'private'
            || ($telegramUserId && (string) $chatId !== (string) $telegramUserId)) {
            return response()->json(['ok' => true]);
        }
        $process = fn () =>
            $this->processMessage($setting, $request, $message, $callbackQuery, $chatId, $telegramUserId,
                $telegramUsername, $text, $callbackQueryId, $callbackMessageId, $photo, $document);
        return app()->bound('cache') ? Cache::lock("userbot:chat:{$setting->id}:{$chatId}", 120)->block(10, $process) : $process();
    }

    private function processMessage($setting, $request, $message, $callbackQuery, $chatId, $telegramUserId,
        $telegramUsername, $text, $callbackQueryId, $callbackMessageId, $photo, $document)
    {
        $multi = Schema::hasTable('user_bot_accounts');
        $managerMessage = !$callbackQuery && (string) $chatId === (string) $setting->owner_telegram_chat_id;
        if ($managerMessage && app(BroadcastQueue::class)->seen($setting->bot_token, (string) $chatId, (int) data_get($message, 'message_id'), (int) $request->input('update_id'))) {
            return response()->json(['ok' => true]);
        }

        $session = UserBotSession::updateOrCreate(
            [
                'setting_id' => $setting->id,
                'telegram_chat_id' => (string) $chatId,
            ],
            [
                'telegram_user_id' => $telegramUserId ? (string) $telegramUserId : null,
                'telegram_username' => $telegramUsername,
            ]
        );

        $bot = new UserBotTelegram($setting->bot_token);

        // Old Telegram buttons must never enter an unrelated checkout flow.
        if ($callbackQuery && str_starts_with($text, 'tools:')) {
            if ($callbackQueryId) $bot->answerCallbackQuery($callbackQueryId, 'این گزینه دیگر در دسترس نیست.');
            return response()->json(['ok'=>true]);
        }

        if (!$callbackQuery && $telegramUserId && str_starts_with($text, '/start fc_')) {
            $joined = FriendContest::channel($setting) ? $this->isUserJoinedChannel($setting, $session) : null;
            FriendContest::enter($setting, $session, substr($text, 7), $joined);
            if (FriendContest::channel($setting) && $joined===null) {
                $this->channelUnavailable($bot,$setting,$session);
            } elseif (FriendContest::channel($setting) && !$joined) {
                $this->sendForceChannelJoinMessage($bot, $setting, $session);
            } elseif ($session->state !== 'buy_waiting_receipt') {
                $this->sendHome($bot, $setting, $session);
            }
            return response()->json(['ok' => true]);
        }

        if ($callbackQuery ? str_starts_with($text, UserBotFinanceReport::CALLBACK) : $text === UserBotFinanceReport::MENU) {
            if (data_get($message, 'chat.type') === 'private'
                && (string) $chatId === (string) $setting->owner_telegram_chat_id
                && (string) $telegramUserId === (string) $chatId
                && $session->state === 'manager') {
                app(UserBotFinanceReport::class)->handle($bot, $setting, $chatId, $text, $callbackQueryId, $callbackMessageId);
            } elseif ($callbackQueryId) {
                $bot->answerCallbackQuery($callbackQueryId);
            }

            return response()->json(['ok' => true]);
        }

        $isVolumePartner = $this->isVolumePartner($setting);
        $isBothPartner = $this->isBothPartner($setting);

        $isVolumeAccount = $session->is_logged_in
            ? $this->isLoggedInVolumeAccount($session)
            : ($isVolumePartner && !$isBothPartner);

        if ($text === '🏠 منوی اصلی' && $session->state === 'store') $text = '/start';
        if ($text === '⬅️ بازگشت' && $session->state === 'store' && !$callbackQuery
            && !$this->shouldBlockForChannelJoin($setting,$session,$unknown)
            && (new StoreBot($bot,$setting,$session))->handle($text,null,(int)data_get($message,'message_id'))) {
            return response()->json(['ok'=>true]);
        }
        if ($text === '/start' || $text === '⬅️ بازگشت') {
            if ($session->state === 'buy_waiting_receipt') {
                $this->expirePendingCardSmsOrder($session);
                $this->deletePendingPaymentMessage($bot, $session);
            }

            if (
                (string) $chatId === (string) $setting->owner_telegram_chat_id
                && $session->state === 'manager_broadcast_waiting'
            ) {
                $session->update([
                    'state' => 'manager',
                    'state_data' => null,
                ]);

                $bot->sendMessage(
                    $chatId,
                    "❌ ارسال پیام گروهی لغو شد",
                    UserBotKeyboard::manager()
                );

                return response()->json(['ok' => true]);
            }

            if (
                (string) $chatId === (string) $setting->owner_telegram_chat_id
                && $session->state === 'manager'
            ) {
                $session->update([
                    'state_data' => null,
                ]);

                $bot->sendMessage(
                    $chatId,
                    "👋 مدیر عزیز\n\nهر زمان رسید جدیدی ارسال شود، برای شما نمایش داده می‌شود",
                    UserBotKeyboard::manager()
                );

                return response()->json(['ok' => true]);
            }

            if ($this->shouldBlockForChannelJoin($setting, $session, $unknown)) {
                if ($unknown) {
                    $this->channelUnavailable($bot,$setting,$session);
                    return response()->json(['ok'=>true]);
                }
                $this->sendForceChannelJoinMessage($bot, $setting, $session);
                return response()->json(['ok' => true]);
            }

            if ($text === StoreBot::BACK && ($session->state_data['order_type'] ?? '') === 'store') {
                $data = $session->state_data;
                if (in_array($session->state, ['buy_waiting_receipt','buy_select_crypto_option'], true)) {
                    foreach (['payment_message_id','card_offer_order_id','card_sms_order_id','card_sms_payable_amount','card_sms_expires_at'] as $k) unset($data[$k]);
                    $session->update(['state'=>'buy_select_payment_method','state_data'=>$data]);
                    $this->sendPaymentMethodSelection($bot,$setting,$session,$chatId);
                    return response()->json(['ok'=>true]);
                }
                if ($session->state==='buy_select_payment_method' && (new StoreBot($bot,$setting,$session))->resume($data)) {
                    return response()->json(['ok'=>true]);
                }
            }

            if ($multi && $text === BotAccounts::BACK) {
                if (str_starts_with((string) $session->state, 'accounts_')
                    && (new BotAccountMenu($bot, $setting, $session))->handle($text)) {
                    return response()->json(['ok' => true]);
                }
                $data = $session->state_data ?? [];
                if (in_array($session->state,['buy_select_payment_method','buy_waiting_offer_code'],true) && isset($data['previous_state'])) {
                    $session->update(['state' => 'buy_username']);
                    $this->askUsername($bot, $chatId);
                    return response()->json(['ok' => true]);
                }
                if ($session->state === 'buy_username' && isset($data['previous_state'])) {
                    $previous = $data['previous_data'];
                    $session->update(['state' => $data['previous_state'], 'state_data' => $previous]);
                    if ($data['previous_state'] === 'buy_waiting_volume_gb') {
                        $bot->sendMessage($chatId, 'لطفاً مقدار حجم مورد نظر را به گیگ وارد کنید:', UserBotKeyboard::back());
                    } else {
                        $bot->sendMessage($chatId, 'لطفاً مدت زمان مورد نظر را انتخاب کنید:', UserBotKeyboard::plans($previous['plans']));
                    }
                    return response()->json(['ok' => true]);
                }
            }

            if ($text === '⬅️ بازگشت' && $session->state === 'help_select_platform') {
                $this->handleConnectionHelp($bot, $setting, $session, '📘 راهنمای اتصال');
                return response()->json(['ok' => true]);
            }

            $session->update([
                'state' => null,
                'state_data' => null,
            ]);

            $this->sendHome($bot, $setting, $session);
            return response()->json(['ok' => true]);
        }

        if (str_starts_with(strtoupper($text), 'SBMGR-')) {
            if (strtoupper($text) === strtoupper((string) $setting->owner_connect_code)) {
            $setting->update([
                'owner_telegram_chat_id' => (string) $chatId,
            ]);

            $session->update([
                'is_logged_in' => false,
                'account_email' => null,
                'account_sub_link' => null,
                'account_snapshot' => null,
                'state' => 'manager',
                'state_data' => null,
            ]);

            $bot->sendMessage(
                $chatId,
                "👋 مدیر عزیز خوش آمدید\n\nاین ربات جهت مدیریت رسیدهای واریزی خرید و تمدید کاربران می‌باشد",
                UserBotKeyboard::manager()
            );
                return response()->json(['ok' => true]);
            }

            $bot->sendMessage($chatId, "⛔ کد ورود مدیر نامعتبر است");
            return response()->json(['ok' => true]);
        }
   
        $giftAction = $callbackQuery ? str_starts_with($text, 'gift:')
            : (in_array($text, [GiftBot::MENU, GiftBot::HISTORY, '/start gifts'], true) || str_starts_with($text, '/start g_'));
        $giftAction = $giftAction && data_get($message, 'chat.type') === 'private' && $telegramUserId && (string)$telegramUserId === (string)$chatId;
        $giftKey = 'growth:join:'.$setting->id.':'.$session->id;
        if ($this->shouldBlockForChannelJoin($setting, $session, $unknown)) {
            if ($giftAction && !$callbackQuery) Cache::put($giftKey, $text, 900);
            if ($unknown) {
                if ($callbackQueryId) $bot->answerCallbackQuery($callbackQueryId);
                $this->channelUnavailable($bot,$setting,$session);
                return response()->json(['ok'=>true]);
            }
            if ($text==='channel_retry' && $callbackQueryId) $bot->answerCallbackQuery($callbackQueryId);
            if ($text === 'userbot_check_join') {
                if ($callbackQueryId) {
                    $bot->answerCallbackQuery($callbackQueryId, '❌ هنوز عضو کانال نیستید', true);
                }

                return response()->json(['ok' => true]);
            }

            $this->sendForceChannelJoinMessage($bot, $setting, $session);
            return response()->json(['ok' => true]);
        }

        $growthPrompt = $callbackQuery && (string)$telegramUserId === (string)$chatId
            ? UserBotTelegram::growthPromptId((array)$message) : 0;
        if ($telegramUserId && (string)$telegramUserId===(string)$chatId && data_get($message,'chat.type')==='private'
            && $session->state!=='manager' && (string)$chatId!==(string)$setting->owner_telegram_chat_id
            && ($callbackQuery ? str_starts_with($text,'wheel:') : in_array($text,[WheelBot::MENU,WheelBot::HISTORY],true))) {
            (new WheelBot($bot,$setting,$session))->handle($text,$callbackQueryId,$growthPrompt);
            return response()->json(['ok'=>true]);
        }

        if ($telegramUserId && ($session->state==='store' || in_array($text,[StoreBot::MENU,StoreBot::HISTORY,'/paysupport'],true)
            || ($callbackQuery && str_starts_with($text,'store:')))
            && (new StoreBot($bot,$setting,$session))->handle($text,$callbackQueryId,(int)data_get($message,'message_id'))) {
            if (!$callbackQuery && $session->state==='buy_select_payment_method' && ($session->state_data['order_type']??null)==='store') {
                $this->sendPaymentMethodSelection($bot,$setting,$session,$chatId);
            }
            return response()->json(['ok'=>true]);
        }

        if ($callbackQuery && str_starts_with($text,'country:')) {
            $bot->countryCallback((string)$chatId,(string)$telegramUserId,$text,(string)$callbackQueryId,(int)$callbackMessageId);
            return response()->json(['ok'=>true]);
        }
        if ($callbackQuery && $text==='channel_retry') $text='userbot_check_join';
        if ($callbackQuery && $telegramUserId && preg_match('/^contest:(menu|terms|results):([1-9][0-9]*)$/D',$text,$match)) {
            if ($callbackQueryId) $bot->answerCallbackQuery($callbackQueryId);
            ContestBot::show($bot,$setting,$session,$match[1],(int)$match[2]);
            if ($match[1] !== 'results') $bot->dismissGrowthPrompt($chatId,$growthPrompt);
            return response()->json(['ok'=>true]);
        }
        if ($text === 'userbot_check_join' && $telegramUserId) {
            FriendContest::joined($setting, $session);
        }

        if (!$callbackQuery && $text === '📜 شرایط کمپین') $text = ContestBot::TERMS;
        if (!$callbackQuery && $telegramUserId && in_array($text, [ContestBot::MENU, ContestBot::SHARE, ContestBot::TERMS], true)) {
            ContestBot::show($bot, $setting, $session, match ($text) {
                ContestBot::SHARE => 'share', ContestBot::TERMS => 'conditions', default => 'menu',
            });
            return response()->json(['ok' => true]);
        }

        if ($giftAction && $callbackQuery && $text === 'gift:home') {
            // An old inline message must not cancel a newer payment or discard its receipt.
            if ($session->state === 'buy_waiting_receipt') {
                $bot->answerCallbackQuery($callbackQueryId, 'ابتدا پرداخت را تکمیل کنید یا از دکمهٔ بازگشتِ پرداخت استفاده کنید.', true);
                return response()->json(['ok' => true]);
            }
            $bot->answerCallbackQuery($callbackQueryId);
            if ((string) $chatId !== (string) $setting->owner_telegram_chat_id && $session->state !== 'manager') {
                $session->update(['state' => null, 'state_data' => null]);
                $this->sendHome($bot, $setting, $session);
                $bot->dismissGrowthPrompt($chatId,$growthPrompt);
            }
            return response()->json(['ok' => true]);
        }

        if ($giftAction) {
            app(GiftBot::class)->handle($bot,$setting,$session,$text,$callbackQueryId,$growthPrompt);
            return response()->json(['ok'=>true]);
        }

        if ($text === 'userbot_check_join') {
            if ($callbackQueryId) {
                $bot->answerCallbackQuery($callbackQueryId, 'عضویت شما تایید شد');
            }

            if ($callbackMessageId) {
                $bot->deleteMessage($chatId, $callbackMessageId);
            }

            $bot->sendMessage($chatId, "✅ عضویت شما تایید شد");
            if (app()->bound('cache') && ($resume = Cache::pull($giftKey))) {
                app(GiftBot::class)->handle($bot,$setting,$session,$resume,null);
                return response()->json(['ok'=>true]);
            }
            $this->sendHome($bot, $setting, $session);
            return response()->json(['ok' => true]);
        }

        if ($text === '📣 ارسال پیام گروهی') {
            if (
                (string) $chatId !== (string) $setting->owner_telegram_chat_id
                || $session->state !== 'manager'
            ) {
                return response()->json(['ok' => true]);
            }

            $session->update([
                'state' => 'manager_broadcast_waiting',
                'state_data' => null,
            ]);

            $bot->sendMessage(
                $chatId,
                "📣 پیام گروهی را ارسال کنید.\n\n📌 این پیام برای کلیه کاربرانی که این ربات را استارت کرده‌ باشند ارسال خواهد شد.\n\nبرای لغو، «⬅️ بازگشت» را بزنید.",
                UserBotKeyboard::back()
            );

            return response()->json(['ok' => true]);
        }

        if ($session->state === 'manager_broadcast_waiting') {
            if ((string) $chatId !== (string) $setting->owner_telegram_chat_id) {
                return response()->json(['ok' => true]);
            }

            if (in_array($text, ['⬅️ بازگشت', 'لغو'], true)) {
                $session->update([
                    'state' => 'manager',
                    'state_data' => null,
                ]);

                $bot->sendMessage(
                    $chatId,
                    "❌ ارسال پیام گروهی لغو شد",
                    UserBotKeyboard::manager()
                );

                return response()->json(['ok' => true]);
            }

            $messageId = $managerMessage ? (int) data_get($message, 'message_id') : 0;
            if (!$messageId) {
                return response()->json(['ok' => true]);
            }

            $queue = app(BroadcastQueue::class);
            $keyboard = UserBotKeyboard::manager();
            $result = $queue->webhook($setting->bot_token, 'users', (int) $setting->id, $session,
                'manager_broadcast_waiting', ['state' => 'manager', 'state_data' => null],
                (string) $chatId, $messageId, (int) $request->input('update_id'), $keyboard);

            return response()->json($queue->webhookReply($result, (string) $chatId, $keyboard));
        }

        if ($text === '❓ سوالات متداول') {
            $bot->sendMessage(
                $chatId,
                $this->frequentlyAskedQuestionsMenuText(),
                UserBotKeyboard::faqMenu()
            );

            return response()->json(['ok' => true]);
        }

        if ($text === 'userbot_faq:menu') {
            if ($callbackQueryId) {
                $bot->answerCallbackQuery($callbackQueryId);
            }

            if ($callbackMessageId) {
                $bot->editMessageText(
                    $chatId,
                    $callbackMessageId,
                    $this->frequentlyAskedQuestionsMenuText(),
                    UserBotKeyboard::faqMenu()
                );
            }

            return response()->json(['ok' => true]);
        }

        if (preg_match('/^userbot_faq:item_(\d+)$/', $text, $matches)) {
            $faqText = app(\App\Services\UserBot\GlobalUserBotFaq::class)->answer((int) $matches[1]);

            if ($faqText === null) {
                if ($callbackQueryId) {
                    $bot->answerCallbackQuery(
                        $callbackQueryId,
                        'این سوال پیدا نشد',
                        true
                    );
                }

                return response()->json(['ok' => true]);
            }

            if ($callbackQueryId) {
                $bot->answerCallbackQuery($callbackQueryId);
            }

            if ($callbackMessageId) {
                $bot->editMessageText(
                    $chatId,
                    $callbackMessageId,
                    $faqText,
                    UserBotKeyboard::faqBack()
                );
            }

            return response()->json(['ok' => true]);
        }

        if (str_starts_with($text, 'userbot_faq:')) {
            if ($callbackQueryId) $bot->answerCallbackQuery($callbackQueryId, 'این سؤال دیگر در فهرست نیست؛ سؤالات متداول را دوباره باز کنید.', true);
            return response()->json(['ok' => true]);
        }

        if ($text === '💬 پشتیبانی') {
            $supportUsername = trim((string) $setting->support_username);

            if ($supportUsername === '') {
                $bot->sendMessage(
                    $chatId,
                    "⚠️ پشتیبانی تنظیم نشده است",
                    $session->is_logged_in ? UserBotKeyboard::forSession($session, $setting) : UserBotKeyboard::guest((bool) $setting->active_users_only, $isVolumePartner && !$isBothPartner)
                );

                return response()->json(['ok' => true]);
            }

            $bot->sendMessage(
                $chatId,
                "برای ارتباط با پشتیبانی روی دکمه زیر بزنید:",
                UserBotKeyboard::support($supportUsername)
            );

            return response()->json(['ok' => true]);
        }
        
        if (preg_match('/^userbot_crypto_paid:(\d+)$/', $text, $m)) {
            $order = UserBotOrder::where('setting_id', $setting->id)
                ->where('id', (int) $m[1])
                ->where('session_id', $session->id)
                ->first();

            if (!$order) {
                if ($callbackQueryId) {
                    $bot->answerCallbackQuery($callbackQueryId, 'سفارش پیدا نشد', true);
                }
                return response()->json(['ok' => true]);
            }

            if ($order->status === 'crypto_checking') {
                if ($callbackMessageId) {
                    $bot->editMessageReplyMarkup($chatId, $callbackMessageId);
                }

                $bot->sendMessage($chatId, "⚠️ پرداخت شما در حال بررسی است.");

                return response()->json(['ok' => true]);
            }

            if ($finalMessage = $this->finalUserBotCryptoOrderMessage((string) $order->status)) {
                if ($callbackMessageId) {
                    $bot->editMessageReplyMarkup($chatId, $callbackMessageId);
                }

                $bot->sendMessage($chatId, $finalMessage);

                return response()->json(['ok' => true]);
            }

            if ($order->status !== 'crypto_pending') {
                if ($callbackMessageId) {
                    $bot->editMessageReplyMarkup($chatId, $callbackMessageId);
                }

                $bot->sendMessage($chatId, "⚠️ این سفارش در حال بررسی می‌باشد و قابل تغییر نیست.");

                return response()->json(['ok' => true]);
            }

            if ($order->crypto_expires_at && now()->greaterThan($order->crypto_expires_at)) {
                $order->update(['status' => 'expired']);

                if ($callbackMessageId) {
                    $bot->editMessageReplyMarkup($chatId, $callbackMessageId);
                }

                $bot->sendMessage($chatId, "⏰ مهلت پرداخت این سفارش به پایان رسیده است.");

                return response()->json(['ok' => true]);
            }

            $order->update(['status' => 'crypto_checking']);

            if ($callbackMessageId) {
                $bot->editMessageReplyMarkup($chatId, $callbackMessageId);
            }

            $bot->sendMessage(
                $chatId,
                "✅ پرداخت شما ثبت شد و سفارش در حال بررسی می‌باشد.\n\nپس از تأیید تراکنش، سفارش شما به‌صورت خودکار انجام خواهد شد.",
                $session->is_logged_in
                    ? UserBotKeyboard::forSession($session, $setting)
                    : UserBotKeyboard::guest((bool) $setting->active_users_only, $isVolumePartner && !$isBothPartner)
            );

            return response()->json(['ok' => true]);
        }

        if (preg_match('/^userbot_crypto_cancel:(\d+)$/', $text, $m)) {
            $order = UserBotOrder::where('setting_id', $setting->id)
                ->where('id', (int) $m[1])
                ->where('session_id', $session->id)
                ->first();

            if (!$order) {
                if ($callbackQueryId) {
                    $bot->answerCallbackQuery($callbackQueryId, 'سفارش پیدا نشد', true);
                }
                return response()->json(['ok' => true]);
            }

            if ($finalMessage = $this->finalUserBotCryptoOrderMessage((string) $order->status)) {
                if ($callbackMessageId) {
                    $bot->editMessageReplyMarkup($chatId, $callbackMessageId);
                }

                $bot->sendMessage($chatId, $finalMessage);

                return response()->json(['ok' => true]);
            }

            if ($order->status !== 'crypto_pending') {
                if ($callbackMessageId) {
                    $bot->editMessageReplyMarkup($chatId, $callbackMessageId);
                }

                $bot->sendMessage($chatId, "⚠️ این سفارش در حال بررسی می‌باشد و قابل لغو نیست.");

                return response()->json(['ok' => true]);
            }
            if (!DB::transaction(function () use ($order) {
                $locked=UserBotOrder::where('status','crypto_pending')->whereNull('crypto_paid_at')->lockForUpdate()->find($order->id);
                return $locked && $locked->update(['status'=>'cancelled']);
            },3)) return response()->json(['ok'=>true]);

            if ($callbackMessageId) {
                $bot->editMessageReplyMarkup($chatId, $callbackMessageId);
            }

            $bot->sendMessage(
                $chatId,
                "✅ سفارش رمزارزی شما لغو شد.",
                $session->is_logged_in
                    ? UserBotKeyboard::forSession($session, $setting)
                    : UserBotKeyboard::guest((bool) $setting->active_users_only, $isVolumePartner && !$isBothPartner)
            );

            return response()->json(['ok' => true]);
        }

        if (preg_match('/^userbot_crypto_retry:(\d+)$/', $text, $m)) {
            if ((string) $chatId !== (string) $setting->owner_telegram_chat_id) {
                return response()->json(['ok' => true]);
            }

            $orderId = (int) $m[1];

            $order = UserBotOrder::where('setting_id', $setting->id)
                ->where('id', $orderId)
                ->where('payment_method', 'crypto')
                ->where('status', 'crypto_retry_pending')
                ->first();

            if (!$order) {
                if ($callbackQueryId) {
                    $bot->answerCallbackQuery($callbackQueryId, 'سفارش پیدا نشد یا قبلاً انجام شده است', true);
                }

                return response()->json(['ok' => true]);
            }

            $result = app(UserBotCryptoOrderVerifier::class)->retryApprove($order->id);

            if (empty($result['ok'])) {
                if ($callbackQueryId) {
                    $bot->answerCallbackQuery($callbackQueryId, 'انجام سفارش ناموفق بود', true);
                }

                $retryText =
                    "⚠️ سفارش انجام نشد.\n\n"
                    . "خطا: " . ($result['message'] ?? 'خطا در انجام سفارش') . "\n\n"
                    . "پس از رفع مشکل، دوباره دکمه تایید مجدد سفارش را بزنید.";

                if ($callbackMessageId) {
                    $bot->editMessageText(
                        $chatId,
                        $callbackMessageId,
                        $retryText,
                        UserBotKeyboard::cryptoRetryOrder($order->id)
                    );
                } else {
                    $bot->sendMessage(
                        $chatId,
                        $retryText,
                        UserBotKeyboard::cryptoRetryOrder($order->id)
                    );
                }

                return response()->json(['ok' => true]);
            }

            if ($callbackQueryId) {
                $bot->answerCallbackQuery($callbackQueryId, 'سفارش با موفقیت انجام شد');
            }

            if ($callbackMessageId) {
                $bot->editMessageText(
                    $chatId,
                    $callbackMessageId,
                    "✅ سفارش با موفقیت انجام و به کاربر تحویل داده شد."
                );
            }

            return response()->json(['ok' => true]);
        }

        if (preg_match('/^(?:✅ تایید سفارش |userbot_approve:)(\d+)$/u', $text, $m)) {
            if ((string) $chatId !== (string) $setting->owner_telegram_chat_id) {
                return response()->json(['ok' => true]);
            }

            $orderId = (int) $m[1];

            $order = UserBotOrder::where(
                    'setting_id',
                    $setting->id
                )
                ->where('id', $orderId)
                ->where(
                    'payment_method',
                    'card'
                )
                ->first();

            if (!$order) {
                $bot->sendMessage($chatId, "⚠️ این سفارش پیدا نشد یا قبلاً تایید/رد شده است", UserBotKeyboard::manager());
                return response()->json(['ok' => true]);
            }

            $result = app(
                UserBotCardOrderApprovalService::class
            )->approve(
                $order,
                'manual'
            );

            if (empty($result['ok'])) {
                $state = (string) (
                    $result['state']
                    ?? 'failed'
                );

                if ($callbackQueryId) {
                    $callbackText = match ($state) {
                        'already_done' =>
                            'سفارش قبلاً انجام شده است',

                        'already_processing' =>
                            'سفارش در حال انجام است',

                        default =>
                            'خطا در تأیید سفارش',
                    };

                    $bot->answerCallbackQuery(
                        $callbackQueryId,
                        $callbackText
                    );
                }

                if ($state === 'already_done') {
                    if ($callbackMessageId) {
                        $bot->editMessageReplyMarkup(
                            $chatId,
                            $callbackMessageId
                        );
                    }

                    return response()->json([
                        'ok' => true,
                    ]);
                }

                if ($state === 'already_processing') {
                    return response()->json([
                        'ok' => true,
                    ]);
                }

                $bot->sendMessage(
                    $chatId,
                    "⚠️ "
                    . (
                        $result['message']
                        ?? 'خطا در تأیید سفارش'
                    )
                    . "\n\nبعد از رفع مشکل، دوباره دکمه تأیید زیر همان رسید را بزنید"
                );

                return response()->json([
                    'ok' => true,
                ]);
            }

            $order = $result['order']
                instanceof UserBotOrder
                    ? $result['order']
                    : $order->fresh();

            app(
                UserBotOrderDeliveryService::class
            )->notifyApproved(
                $setting,
                $order,
                $result,
                'manual'
            );

            if ($callbackQueryId) {
                $bot->answerCallbackQuery(
                    $callbackQueryId,
                    'سفارش تایید شد'
                );
            }

            return response()->json(['ok' => true]);
        }

        if (
            preg_match(
                '/^userbot_sms_retry:(\d+)$/',
                $text,
                $m
            )
        ) {
            if (
                (string) $chatId
                !==
                (string) $setting->owner_telegram_chat_id
            ) {
                return response()->json([
                    'ok' => true,
                ]);
            }

            $orderId = (int) $m[1];

            $order = UserBotOrder::where(
                    'setting_id',
                    $setting->id
                )
                ->where('id', $orderId)
                ->where(
                    'payment_method',
                    'card'
                )
                ->first();

            if (!$order) {
                if ($callbackQueryId) {
                    $bot->answerCallbackQuery(
                        $callbackQueryId,
                        'سفارش پیدا نشد'
                    );
                }

                return response()->json([
                    'ok' => true,
                ]);
            }

            $result = app(
                UserBotCardOrderApprovalService::class
            )->retrySms(
                (int) $order->id
            );

            if (empty($result['ok'])) {
                $state = (string) (
                    $result['state']
                    ?? 'failed'
                );

                if ($callbackQueryId) {
                    $bot->answerCallbackQuery(
                        $callbackQueryId,
                        match ($state) {
                            'already_done' =>
                                'سفارش قبلاً انجام شده است',

                            'already_processing' =>
                                'سفارش در حال انجام است',

                            default =>
                                'انجام سفارش ناموفق بود',
                        }
                    );
                }

                if ($state === 'retry_pending') {
                    $retryOrder =
                        $result['order']
                            instanceof UserBotOrder
                                ? $result['order']
                                : $order->fresh();

                    app(
                        UserBotOrderDeliveryService::class
                    )->notifyRetryPending(
                        $setting,
                        $retryOrder,
                        (string) (
                            $result['message']
                            ?? 'خطا در انجام سفارش'
                        )
                    );
                }

                return response()->json([
                    'ok' => true,
                ]);
            }

            $approvedOrder =
                $result['order']
                    instanceof UserBotOrder
                        ? $result['order']
                        : $order->fresh();

            app(
                UserBotOrderDeliveryService::class
            )->notifyApproved(
                $setting,
                $approvedOrder,
                $result,
                'sms_retry'
            );

            if ($callbackQueryId) {
                $bot->answerCallbackQuery(
                    $callbackQueryId,
                    'سفارش با موفقیت انجام شد'
                );
            }

            if ($callbackMessageId) {
                $bot->editMessageReplyMarkup(
                    $chatId,
                    $callbackMessageId
                );
            }

            return response()->json([
                'ok' => true,
            ]);
        }

        if (preg_match('/^(?:❌ رد سفارش |userbot_reject:)(\d+)$/u', $text, $m)) {
            if ((string) $chatId !== (string) $setting->owner_telegram_chat_id) {
                return response()->json(['ok' => true]);
            }

            $orderId = (int) $m[1];

            $order = UserBotOrder::where('setting_id', $setting->id)
                ->where('id', $orderId)
                ->where('status', 'pending')
                ->first();

            if (!$order) {
                $bot->sendMessage($chatId, "⚠️ این سفارش پیدا نشد یا قبلاً تایید/رد شده است", UserBotKeyboard::manager());
                return response()->json(['ok' => true]);
            }

            $orderNo = $this->orderNumber($order);

            if (!DB::transaction(function () use ($order) {
                $locked=UserBotOrder::where('status','pending')->whereNull('payment_confirmed_at')->lockForUpdate()->find($order->id);
                return $locked && $locked->update(['status'=>'rejected','rejected_at'=>now(),'card_sms_match_key'=>null]);
            },3)) return response()->json(['ok'=>true]);

            $bot->sendMessage($chatId, "❌ سفارش شماره {$orderNo} رد شد", UserBotKeyboard::manager());
            $this->deleteBuyerPaymentMessage($bot, $order);
            if ($callbackQueryId) {
                $bot->answerCallbackQuery($callbackQueryId, 'سفارش رد شد');
            }

            if ($callbackMessageId) {
                $bot->editMessageReplyMarkup($chatId, $callbackMessageId);
            }
            $buyerSession = UserBotSession::find($order->session_id);

            if ($buyerSession) {
                $bot->sendMessage(
                    $buyerSession->telegram_chat_id,
                    "❌ رسید پرداخت شما تأیید نشد\n\n🧾 شماره سفارش: <b>{$orderNo}</b>\n\nبرای پیگیری سفارش با پشتیبانی تماس بگیرید.",
                    $buyerSession->is_logged_in ? UserBotKeyboard::forSession($buyerSession, $setting) : (new BotAccounts($setting,$buyerSession))->guestHome($isVolumePartner && !$isBothPartner)
                );
            }

            return response()->json(['ok' => true]);
        }

        if ($multi && !$callbackQuery && $session->state !== 'manager') {
            if ($session->state === 'buy_username') {
                $data = $session->state_data;
                try {
                    unset($data['offer_step_done'],$data['offer_code']);
                    $data['requested_email'] = BotUsername::requested($text, (string) DB::table('panel_users')->where('id', $setting->owner_id)->value('code'));
                } catch (\DomainException $e) {
                    $this->askUsername($bot, $chatId, '⚠️ '.e($e->getMessage()));
                    return response()->json(['ok' => true]);
                }
                $session->update(['state' => 'buy_select_payment_method',
                    'state_data' => $this->withOfferQuote($setting, $session, $data, $data['offer_code'] ?? null)]);
                $this->sendPaymentMethodSelection($bot, $setting, $session, $chatId);
                return response()->json(['ok' => true]);
            }
            if ($session->state === 'buy_waiting_receipt' && $text !== '' && !$photo && !$document) {
                $bot->sendMessage($chatId, BotOrderMessages::receiptPrompt(!empty($session->state_data['card_sms_order_id'])), UserBotKeyboard::back());
                return response()->json(['ok' => true]);
            }
            if ((new BotAccountMenu($bot, $setting, $session))->handle($text)) {
                return response()->json(['ok' => true]);
            }
        }

        if (!$multi && $text === '🔐 ورود') {
            $session->update(['state' => 'waiting_login_link']);
            $bot->sendMessage($chatId, "🔐 لطفاً لینک اکانت خود را ارسال کنید", UserBotKeyboard::back());
            return response()->json(['ok' => true]);
        }

        if (!$multi && $session->state === 'waiting_login_link') {
            $resolved = app(UserBotAccountResolver::class)->resolve($setting, $text);

            if (!$resolved) {
                $bot->sendMessage(
                    $chatId,
                    "⛔️ دسترسی غیرمجاز\n\nلطفاً لینک صحیح اکانت خود را ارسال کنید.",
                    UserBotKeyboard::back()
                );

                return response()->json(['ok' => true]);
            }

            $session->update([
                'is_logged_in' => true,
                'account_email' => $resolved['email'],
                'account_sub_link' => $resolved['sub_link'],
                'account_snapshot' => $resolved['snapshot'],
                'state' => null,
                'state_data' => null,
            ]);

            $account = DB::table('v2_user')->where('id', $resolved['snapshot']['id'])->first() ?? (object) $resolved['snapshot'];

            $bot->sendMessage(
                $chatId,
                "✅ ورود با موفقیت انجام شد\n\n".BotAccountMessages::identity($account),
                UserBotKeyboard::forSession($session, $setting)
            );

            return response()->json(['ok' => true]);
        }

        if (
            in_array($text, [
                '🧾 رسیدهای بررسی‌ نشده',
                '🧾 رسیدهای بررسی ‌نشده',
                '🧾 رسیدهای بررسی نشده',
            ], true)
            && (string) $chatId === (string) $setting->owner_telegram_chat_id
            && $session->state === 'manager'
        ) {
            $this->resendPendingUserBotOrders($bot, $setting, $chatId);

            return response()->json(['ok' => true]);
        }

        if ($text === '🚪 خروج') {
            $session->update([
                'is_logged_in' => false,
                'account_email' => null,
                'account_sub_link' => null,
                'account_snapshot' => null,
                'state' => null,
                'state_data' => null,
            ]);

            $bot->sendMessage($chatId, "🚪 شما از حساب خارج شدید", UserBotKeyboard::guest((bool) $setting->active_users_only, $isVolumePartner && !$isBothPartner));
            return response()->json(['ok' => true]);
        }

        if ($text === '👤 مشاهده اطلاعات کاربری') {
            if (!$session->is_logged_in) {
                $session->update(['state' => 'waiting_login_link']);

                $bot->sendMessage(
                    $chatId,
                    "🔐 لطفاً ابتدا به اکانت خود وارد شوید\n\nلینک اکانت خود را ارسال کنید",
                    UserBotKeyboard::back()
                );

                return response()->json(['ok' => true]);
            }

            $resolver = app(UserBotAccountResolver::class);
            $resolved = $resolver->findCurrent($setting, $session->account_sub_link);

            if (!$resolved) {
                $session->update([
                    'is_logged_in' => false,
                    'account_email' => null,
                    'account_sub_link' => null,
                    'account_snapshot' => null,
                    'state' => 'waiting_login_link',
                ]);

                $bot->sendMessage(
                    $chatId,
                    "⛔ دسترسی غیرمجاز\n\nلطفاً دوباره لینک اکانت خود را ارسال کنید",
                    UserBotKeyboard::back()
                );

                return response()->json(['ok' => true]);
            }

            $session->update([
                'account_email' => $resolved['email'],
                'account_sub_link' => $resolved['sub_link'],
                'account_snapshot' => $resolved['snapshot'],
            ]);

            $subscribeUrl = \App\Utils\Helper::getSubscribeUrl((string) $resolved['token']);
            $accountInfo = $resolver->accountInfoText($resolved['snapshot'], $subscribeUrl);
            $account=DB::table('v2_user')->where('email',$resolved['email'])->first();
            $keyboard=UserBotKeyboard::forSession($session, $setting);
            $bot->sendAccount($chatId, $account, $subscribeUrl, $accountInfo, $keyboard);

            return response()->json(['ok' => true]);
        }

        if (in_array($text, ['🔄 تمدید اکانت', '➕ خرید ترافیک'], true)) {
            if (!$session->is_logged_in) {
                $session->update(['state' => 'waiting_login_link']);

                $bot->sendMessage(
                    $chatId,
                    "🔐 لطفاً ابتدا به اکانت خود وارد شوید\n\nلینک اکانت خود را ارسال کنید",
                    UserBotKeyboard::back()
                );

                return response()->json(['ok' => true]);
            }

            $live = DB::table('v2_user')->where('email', $session->account_email)->first();
            if (!$live) { $bot->sendMessage($chatId, '⚠️ اکانت یافت نشد؛ دوباره وارد شوید.'); return response()->json(['ok' => true]); }
            $reserveService = app(\App\Services\SubscriptionReservationService::class);
            $freshSnapshot = array_intersect_key((array) $live, array_flip(['id', 'email', 'plan_id', 'account_plan_name', 'account_group_type', 'account_tariff_group_id', 'account_plan_key', 'transfer_enable', 'u', 'd', 'expired_at', 'banned', 'service_type', 'device_limit', 'last_reset_at', 'reset_count', 'traffic_warning_version']));
            $freshSnapshot['reservation'] = $reserveService->current((int) $live->id);
            $session->update(['account_snapshot' => $freshSnapshot]);
            $isVolumeAccount = app(\App\Services\AccountTariffResolver::class)->isVolume($live);
            if ($text === '➕ خرید ترافیک' && ($live->service_type ?? '') === 'smartdns') {
                $bot->sendMessage($chatId, "ℹ️ ترافیک سرویس Smart DNS نامحدود است.\n\nنیازی به خرید ترافیک اضافه نیست.");
                return response()->json(['ok' => true]);
            }
            if ($text === '➕ خرید ترافیک' && !$isVolumeAccount && !$reserveService->periodic($live)) {
                $bot->sendMessage($chatId, '⚠️ خرید ترافیک اضافه برای این طرح فعال نیست؛ از گزینه «🔄 تمدید اکانت» استفاده کنید.');
                return response()->json(['ok' => true]);
            }
            if ($text === '🔄 تمدید اکانت' || $isVolumeAccount) {
                try { $reserveService->assertAvailable($live); }
                catch (\DomainException $e) {
                    $reserve = $reserveService->current((int) $live->id);
                    $bot->sendMessage($chatId, $reserve ? BotAccountMessages::alreadyReserved($live, $reserve) : '⚠️ '.e($e->getMessage()));
                    return response()->json(['ok' => true]);
                }
            }

            if ($text === '➕ خرید ترافیک') {
                if ($this->blockExpiredTimeAccountTrafficPurchase($bot, $setting, $session, $chatId)) {
                    return response()->json(['ok' => true]);
                }

                $session->refresh();
                $isVolumeAccount = $this->isLoggedInVolumeAccount($session);

                $trafficPlans = UserBotPlan::orderedForSetting((int) $setting->id)
                    ->filter(fn ($p) => $isVolumeAccount
                        ? $this->isVolumePlanKey((string) $p->plan_key)
                        : $this->isTrafficPlanKey((string) $p->plan_key)
                    )
                    ->filter(fn ($p) => UserBotPlan::availableTo($setting, (string) $p->plan_key))
                    ->values();

                $trafficPlans = app(\App\Services\UserBot\UserBotTrafficPricing::class)->forAccount(
                    $trafficPlans,
                    (object) ($session->account_snapshot ?: [])
                );

                if ($trafficPlans->isEmpty()) {
                    $bot->sendMessage($chatId, "⚠️ تعرفه فروش ترافیک برای طرح اکانت شما فعال نیست؛ با پشتیبانی تماس بگیرید", UserBotKeyboard::forSession($session, $setting));
                    return response()->json(['ok' => true]);
                }

                if ($isVolumeAccount && $trafficPlans->count() > 1) {
                    $session->update([
                        'state' => 'traffic_select_group',
                        'state_data' => [
                            'plans' => $trafficPlans->map(fn ($p) => [
                                'id' => $p->id,
                                'plan_key' => $p->plan_key,
                                'group_name' => $this->groupNameOf($p),
                                'title' => $p->title,
                                'price' => (int) $p->price,
                                'description' => $p->description,
                            ])->values()->all(),
                        ],
                    ]);

                    $bot->sendMessage(
                        $chatId,
                        "➕ لطفاً طرح حجمی مورد نظر برای خرید ترافیک را انتخاب کنید:",
                        $this->planGroupKeyboard($session)
                    );

                    return response()->json(['ok' => true]);
                }

                $trafficPlan = $trafficPlans->first();

                $session->update([
                    'state' => 'traffic_waiting_gb',
                    'state_data' => [
                        'traffic_plan' => [
                            'plan_key' => $trafficPlan->plan_key,
                            'group_name' => $this->groupNameOf($trafficPlan),
                            'title' => $trafficPlan->title,
                            'price' => (int) $trafficPlan->price,
                            'description' => $trafficPlan->description,
                        ],
                    ],
                ]);

                $bot->sendMessage($chatId, BotOrderMessages::trafficPrompt($live, (int) $trafficPlan->price,
                    $isVolumeAccount ? '' : '⚠️ خرید ترافیک اضافه باعث تمدید اعتبار اکانت نمی‌شود.',
                    $isVolumeAccount ? \App\Services\VolumeTrafficPolicy::label(\App\Services\VolumeTrafficPolicy::minimumForPlanKey((string) $trafficPlan->plan_key)) : ''),
                    UserBotKeyboard::back());

                return response()->json(['ok' => true]);
            }

            if ($text === '🔄 تمدید اکانت') {

                if ($isVolumeAccount && !\App\Services\Growth\Gifts::isTrial($live)) {
                    $bot->sendMessage($chatId, "⚠️ برای پلن حجمی، گزینه تمدید فعال نیست", UserBotKeyboard::forSession($session, $setting));
                    return response()->json(['ok' => true]);
                }

                $plans = (new BotAccounts($setting, $session))->renewalPlans($live);

                if ($plans->isEmpty()) {
                    $bot->sendMessage($chatId, "⚠️ طرح تمدید فعالی برای اکانت شما وجود ندارد؛ از گزینه «🛒 خرید اکانت» استفاده کنید.", UserBotKeyboard::forSession($session, $setting));
                    return response()->json(['ok' => true]);
                }


                $session->update([
                    'state' => 'renew_select_group',
                    'state_data' => [
                        'plans' => $plans->map(fn ($p) => [
                            'id' => $p->id,
                            'plan_key' => $p->plan_key,
                            'group_name' => $this->groupNameOf($p),
                            'title' => $p->title,
                            'price' => (int) $p->price,
                            'description' => $p->description,
                        ])->values()->all(),
                    ],
                ]);

                $bot->sendMessage(
                    $chatId,
                    "لطفاً طرح تمدید را انتخاب کنید:",
                    $this->planGroupKeyboard($session)
                );

                return response()->json(['ok' => true]);
            }
        }

        if ($session->state === 'traffic_select_group' && str_starts_with($text, '📁 ')) {
            $stateData = $session->state_data ?: [];
            $trafficPlan = UserBotPlanGroups::select(
                $stateData['plans'] ?? [], $stateData['group_options'] ?? null, $text
            )[0] ?? null;

            if (!$trafficPlan) {
                $bot->sendMessage($chatId, "⚠️ طرح حجمی انتخاب‌شده معتبر نیست", UserBotKeyboard::back());
                return response()->json(['ok' => true]);
            }

            $session->update([
                'state' => 'traffic_waiting_gb',
                'state_data' => [
                    'traffic_plan' => $trafficPlan,
                ],
            ]);

            $account = DB::table('v2_user')->where('email', $session->account_email)->first() ?? (object) ($session->account_snapshot ?? []);
            $bot->sendMessage($chatId, BotOrderMessages::trafficPrompt($account, (int) ($trafficPlan['price'] ?? 0),
                minimum: \App\Services\VolumeTrafficPolicy::label(\App\Services\VolumeTrafficPolicy::minimumForPlanKey((string) $trafficPlan['plan_key']))),
                UserBotKeyboard::back());

            return response()->json(['ok' => true]);
        }

        if ($session->state === 'buy_select_service' && in_array($text, BotAccountMessages::SERVICE_OPTIONS, true)) {
            $type = array_search($text, BotAccountMessages::SERVICE_OPTIONS, true);
            $plans=collect($session->state_data['plans']??[])->filter(fn ($p) => BotAccountMessages::serviceOption($p['service_type']) === $type)->values();
            $session->update(['state'=>'buy_select_group','state_data'=>['plans'=>$plans->all()]]);
            $bot->sendMessage($chatId,'طرح مورد نظر را انتخاب کنید:',$this->planGroupKeyboard($session));
            return response()->json(['ok'=>true]);
        }

        if (in_array($session->state, ['buy_select_group', 'renew_select_group'], true) && str_starts_with($text, '📁 ')) {
            $stateData = $session->state_data ?: [];
            $plans = collect(UserBotPlanGroups::select(
                $stateData['plans'] ?? [], $stateData['group_options'] ?? null, $text
            ));

            if ($plans->isEmpty()) {
                $bot->sendMessage($chatId, "⚠️ طرح انتخاب‌شده معتبر نیست", UserBotKeyboard::back());
                return response()->json(['ok' => true]);
            }

            if ($plans->count() === 1 && $this->isVolumePlanKey((string)($plans->first()['plan_key'] ?? ''))) {
                $selected = $plans->first();

                $session->update([
                    'state' => 'buy_waiting_volume_gb',
                    'state_data' => [
                        'order_type' => $session->state === 'renew_select_group' ? 'renew_account' : 'buy_account',
                        'selected_plan' => $selected,
                    ],
                ]);

                $bot->sendMessage(
                    $chatId,
                    "📦 <b>" . e(UserBotPlanGroups::displayName((string) ($selected['group_name'] ?? $selected['title']))) . "</b>\n\n"
                    . "📝 " . e((string)($selected['description'] ?? '')) . "\n\n"
                    . "💰 قیمت هر گیگ: <b>" . number_format((int)($selected['price'] ?? 0)) . " تومان</b>\n\n"
                    . \App\Services\VolumeTrafficPolicy::label(\App\Services\VolumeTrafficPolicy::minimumForPlanKey((string) $selected['plan_key'])) . "\n\n"
                    . "لطفاً مقدار حجم مورد نظر را به گیگ وارد کنید:",
                    UserBotKeyboard::back()
                );

                return response()->json(['ok' => true]);
            }

            $keyboardPlans = app(UserBotOffers::class)->keyboardPlans($setting, $session, $plans);
            $session->update([
                'state' => $session->state === 'buy_select_group' ? 'buy_select_plan' : 'renew_select_plan',
                'state_data' => ['plans' => $keyboardPlans],
            ]);

            $bot->sendMessage(
                $chatId,
                "مدت اکانت را برای طرح «".BotAccountMessages::display((string) $plans->first()['group_name'])."» انتخاب کنید:",
                UserBotKeyboard::plans($keyboardPlans)
            );

            return response()->json(['ok' => true]);
        }

        if ($session->state === 'renew_select_plan' && (str_starts_with($text, '📅 ') || str_starts_with($text, '🧾 '))) {
            $stateData = $session->state_data ?: [];
            $selected = UserBotKeyboard::selectedPlan($stateData['plans'] ?? [], $text);

            if (!$selected) {
                $bot->sendMessage($chatId, "⚠️ طرح انتخاب‌شده معتبر نیست", UserBotKeyboard::back());
                return response()->json(['ok' => true]);
            }

            $session->update([
                'state' => 'buy_select_payment_method',
                'state_data' => $this->withOfferQuote($setting, $session, [
                    'order_type' => 'renew_account',
                    'selected_plan' => $selected,
                    'traffic_gb' => null,
                ]),
            ]);

            $this->sendPaymentMethodSelection($bot, $setting, $session, $chatId);

            return response()->json(['ok' => true]);

        }

        if ($session->state === 'buy_select_plan' && (str_starts_with($text, '📅 ') || str_starts_with($text, '🧾 '))) {
            $stateData = $session->state_data ?: [];
            $selected = UserBotKeyboard::selectedPlan($stateData['plans'] ?? [], $text);

            if (!$selected) {
                $bot->sendMessage($chatId, "⚠️ طرح انتخاب‌شده معتبر نیست", UserBotKeyboard::back());
                return response()->json(['ok' => true]);
            }

            $isVolume = $this->isVolumePlanKey((string) ($selected['plan_key'] ?? ''));

            if ($isVolume) {
                $session->update([
                    'state' => 'buy_waiting_volume_gb',
                    'state_data' => [
                        'order_type' => 'buy_account',
                        'selected_plan' => $selected,
                    ],
                ]);

                $bot->sendMessage(
                    $chatId,
                    "📦 <b>{$selected['title']}</b>\n\n"
                    . "📝 {$selected['description']}\n\n"
                    . "💰 قیمت هر گیگ: <b>" . number_format((int) $selected['price']) . " تومان</b>\n\n"
                    . \App\Services\VolumeTrafficPolicy::label(\App\Services\VolumeTrafficPolicy::minimumForPlanKey((string) $selected['plan_key'])) . "\n\n"
                    . "لطفاً مقدار حجم مورد نظر را به گیگ وارد کنید:",
                    UserBotKeyboard::back()
                );

                return response()->json(['ok' => true]);
            }

            $this->startAccountPurchasePayment($bot, $setting, $session, $chatId, $selected);
            return response()->json(['ok' => true]);
        }

        if ($session->state === 'buy_waiting_volume_gb') {
            $gb = $this->normalizePositiveInt($text);

            if ($gb <= 0) {
                $bot->sendMessage($chatId, "⚠️ لطفاً مقدار حجم را به عدد وارد کنید. مثال: 10", UserBotKeyboard::back());
                return response()->json(['ok' => true]);
            }

            $stateData = $session->state_data ?: [];
            $selected = $stateData['selected_plan'] ?? null;

            if (!$selected) {
                $session->update(['state' => null, 'state_data' => null]);
                $bot->sendMessage($chatId, "⚠️ اطلاعات طرح پیدا نشد. دوباره خرید را شروع کنید", UserBotKeyboard::guest((bool) $setting->active_users_only, $isVolumePartner && !$isBothPartner));
                return response()->json(['ok' => true]);
            }

            $minimum = \App\Services\VolumeTrafficPolicy::minimumForPlanKey((string) $selected['plan_key']);
            if ($gb < $minimum) {
                $bot->sendMessage($chatId, \App\Services\VolumeTrafficPolicy::message($minimum), UserBotKeyboard::back());
                return response()->json(['ok' => true]);
            }

            if (($stateData['order_type'] ?? '') === 'renew_account') {
                $session->update(['state' => 'buy_select_payment_method',
                    'state_data' => $this->withOfferQuote($setting, $session, [
                        'order_type' => 'renew_account', 'selected_plan' => $selected, 'traffic_gb' => $gb,
                    ])]);
                $this->sendPaymentMethodSelection($bot, $setting, $session, $chatId);
            } else {
                $this->startAccountPurchasePayment($bot, $setting, $session, $chatId, $selected, $gb);
            }

            return response()->json(['ok' => true]);
        }

        if ($session->state === 'traffic_waiting_gb') {
            if ($this->blockExpiredTimeAccountTrafficPurchase($bot, $setting, $session, $chatId)) {
                return response()->json(['ok' => true]);
            }

            $session->refresh();
            $isVolumeAccount = $this->isLoggedInVolumeAccount($session);

            $gb = $this->normalizePositiveInt($text);

            if ($gb <= 0) {
                $bot->sendMessage($chatId, "⚠️ لطفاً مقدار ترافیک را به عدد وارد کنید. مثال: 10", UserBotKeyboard::back());
                return response()->json(['ok' => true]);
            }

            $stateData = $session->state_data ?: [];
            $trafficPlan = $stateData['traffic_plan'] ?? null;

            if (!$trafficPlan) {
                $session->update(['state' => null, 'state_data' => null]);
                $bot->sendMessage($chatId, "⚠️ تعرفه ترافیک پیدا نشد. دوباره تلاش کنید", UserBotKeyboard::forSession($session, $setting));
                return response()->json(['ok' => true]);
            }

            $minimum = $this->isVolumePlanKey((string) ($trafficPlan['plan_key'] ?? ''))
                ? \App\Services\VolumeTrafficPolicy::minimumForPlanKey((string) $trafficPlan['plan_key']) : 1;
            if ($gb < $minimum) {
                $bot->sendMessage($chatId, \App\Services\VolumeTrafficPolicy::message($minimum), UserBotKeyboard::back());
                return response()->json(['ok' => true]);
            }

            $amount = $gb * (int) $trafficPlan['price'];

            $session->update([
                'state' => 'buy_select_payment_method',
                'state_data' => [
                    'order_type' => 'buy_traffic',
                    'selected_plan' => $trafficPlan,
                    'amount' => $amount,
                    'traffic_gb' => $gb,
                ],
            ]);

            $this->sendPaymentMethodSelection($bot, $setting, $session, $chatId);

            return response()->json(['ok' => true]);
        }
        
        if ($session->state === 'buy_waiting_offer_code') {
            $data = $session->state_data ?? [];
            if ($text === 'کد تخفیف ندارم') {
                $data=$this->withOfferQuote($setting,$session,$data);
                $data['offer_step_done']=true;
                $session->update(['state'=>'buy_select_payment_method','state_data'=>$data]);
                $this->sendPaymentMethodSelection($bot,$setting,$session,$chatId);
                return response()->json(['ok'=>true]);
            }
            $code = strtoupper(trim($text));
            $valid = preg_match('/^[A-Z0-9_-]{3,24}$/D', $code) === 1;
            $updated = $this->withOfferQuote($setting, $session, $data, $valid ? $code : null);
            $quote = $updated['offer_quote'] ?? null;
            if ($quote === null) {
                $this->refreshOfferQuote($bot, $setting, $session, $chatId);
                return response()->json(['ok' => true]);
            }
            $notice = match ($valid ? $quote['code_error'] : 'invalid') {
                'invalid' => '⚠️ کد تخفیف نامعتبر است.',
                'sold_out' => '⚠️ ظرفیت استفاده از این کد به پایان رسیده است.',
                'buyer_limit' => '⚠️ سقف استفادهٔ شما از این کد به پایان رسیده است.',
                'unavailable' => '⚠️ این کد برای این سفارش قابل استفاده نیست.',
                default => $quote['uses_code'] ? '✅ کد تخفیف اعمال شد.' : 'ℹ️ قیمت سفارش با این کد تغییری نمی‌کند.',
            };
            if (!$valid || !empty($quote['code_error'])) {
                $bot->sendMessage($chatId, $notice."\nدوباره کد را وارد کنید", UserBotKeyboard::offerCode());
                return response()->json(['ok'=>true]);
            }
            $updated['offer_step_done']=true;
            $session->update(['state' => 'buy_select_payment_method', 'state_data' => $updated]);
            $this->sendPaymentMethodSelection($bot, $setting, $session, $chatId, $notice);
            return response()->json(['ok' => true]);
        }

        if ($session->state === 'buy_select_payment_method') {
            if (!$this->selectedPlanReady($bot, $setting, $session, $chatId)) return response()->json(['ok' => true]);
            $stateData = $session->state_data ?: [];

            if (
                ($stateData['order_type'] ?? null) === 'buy_traffic'
                && $this->blockExpiredTimeAccountTrafficPurchase($bot, $setting, $session, $chatId)
            ) {
                return response()->json(['ok' => true]);
            }

            $session->refresh();
            $isVolumeAccount = $session->is_logged_in
                ? $this->isLoggedInVolumeAccount($session)
                : ($isVolumePartner && !$isBothPartner);

            if ($text === '💳 کارت به کارت') {
                if (!(bool) $setting->card_payment_enabled) {
                    $bot->sendMessage(
                        $chatId,
                        "⛔ روش پرداخت کارت به کارت فعال نیست",
                        UserBotKeyboard::paymentMethods(
                            false,
                            (bool) $setting->crypto_payment_enabled
                        )
                    );

                    return response()->json(['ok' => true]);
                }

                try {
                    if ((bool) $setting->card_sms_auto_approve_enabled) {
                        $cardOrder = app(UserBotCardPaymentIntentService::class)->create($setting, $session, $stateData);
                        $stateData['card_sms_order_id'] = $cardOrder->id;
                        $stateData['card_sms_payable_amount'] = (int) $cardOrder->card_sms_payable_amount;
                        $stateData['card_sms_expires_at'] = $cardOrder->card_sms_expires_at?->toIso8601String();
                    } elseif (($stateData['order_type']??null)==='store' || isset($stateData['requested_email']) || array_key_exists('offer_quote', $stateData)
                        || \App\Services\WireGuardCapacity::plan((string) ($stateData['selected_plan']['plan_key'] ?? ''))) {
                        $cardOrder = $this->createReservedCardOrder($setting, $session, $stateData);
                        if ($cardOrder) {
                            $stateData['card_offer_order_id'] = $cardOrder->id;
                        }
                    }
                } catch (UserBotOfferChanged) {
                    $this->refreshOfferQuote($bot, $setting, $session, $chatId);
                    return response()->json(['ok' => true]);
                } catch (\DomainException $e) {
                    $bot->sendMessage($chatId, '⚠️ '.e($e->getMessage()), UserBotKeyboard::back());
                    return response()->json(['ok' => true]);
                } catch (\Throwable $e) {
                    report($e);
                    $bot->sendMessage($chatId, '⚠️ ساخت درخواست پرداخت انجام نشد. چند لحظه بعد دوباره تلاش کنید.', UserBotKeyboard::back());
                    return response()->json(['ok' => true]);
                }

                $session->update([
                    'state' => 'buy_waiting_receipt',
                    'state_data' => $stateData,
                ]);

                $this->sendCardPaymentMessage(
                    $bot,
                    $setting,
                    $session->fresh()
                );

                return response()->json(['ok' => true]);
            }

            if ($text === '💲 ارز دیجیتال') {
                if (!(bool) $setting->crypto_payment_enabled || $this->activeUserBotCryptoOptions($setting)->isEmpty()) {
                    $bot->sendMessage($chatId, "⛔ روش پرداخت ارز دیجیتال فعال نیست", UserBotKeyboard::paymentMethods((bool) $setting->card_payment_enabled, false));
                    return response()->json(['ok' => true]);
                }

                $session->update([
                    'state' => 'buy_select_crypto_option',
                    'state_data' => $stateData,
                ]);

                $bot->sendMessage(
                    $chatId,
                    "💲 ارز و شبکه پرداخت را انتخاب کنید:",
                    UserBotKeyboard::cryptoOptions($this->activeUserBotCryptoOptions($setting)->toArray())
                );

                return response()->json(['ok' => true]);
            }

            $this->sendPaymentMethodSelection($bot, $setting, $session, $chatId);
            return response()->json(['ok' => true]);
        }

        if ($session->state === 'buy_select_crypto_option') {
            if (!$this->selectedPlanReady($bot, $setting, $session, $chatId)) return response()->json(['ok' => true]);
            $option = $this->detectUserBotCryptoOptionFromText($setting, $text);

            if (!$option) {
                $bot->sendMessage(
                    $chatId,
                    "لطفاً یکی از ارزهای فعال جهت انتقال را انتخاب کنید:",
                    UserBotKeyboard::cryptoOptions($this->activeUserBotCryptoOptions($setting)->toArray())
                );
                return response()->json(['ok' => true]);
            }

            $stateData = $session->state_data ?: [];
            $stateData['crypto_asset'] = $option->asset;
            $stateData['crypto_network'] = $option->network;

            $session->update([
                'state' => 'buy_select_payment_method',
                'state_data' => $stateData,
            ]);

            $this->createUserBotCryptoOrder(
                $bot,
                $setting,
                $session->fresh(),
                $chatId,
                $isVolumePartner,
                $isBothPartner,
                $isVolumeAccount
            );

            return response()->json(['ok' => true]);
        }

        if ($session->state === 'buy_waiting_receipt') {
            $stateData = $session->state_data ?: [];
            $selected = $stateData['selected_plan'] ?? null;
            $amount = (int) ($stateData['amount'] ?? 0);
            $trafficGb = $stateData['traffic_gb'] ?? null;
            $orderType = $stateData['order_type'] ?? 'buy_account';

            if (
                $orderType === 'buy_traffic'
                && $this->blockExpiredTimeAccountTrafficPurchase($bot, $setting, $session, $chatId)
            ) {
                return response()->json(['ok' => true]);
            }

            $session->refresh();
            $isVolumeAccount = $session->is_logged_in
                ? $this->isLoggedInVolumeAccount($session)
                : ($isVolumePartner && !$isBothPartner);

            if (!$selected || $amount <= 0) {
                $session->update(['state' => null, 'state_data' => null]);
                $bot->sendMessage($chatId, "⚠️ اطلاعات سفارش ناقص است. لطفاً دوباره شروع کنید", UserBotKeyboard::guest((bool) $setting->active_users_only, $isVolumePartner && !$isBothPartner));
                return response()->json(['ok' => true]);
            }

            $fileId = null;
            $fileUniqueId = null;

            if (is_array($photo) && count($photo)) {
                $bestPhoto = end($photo);
                $fileId = $bestPhoto['file_id'] ?? null;
                $fileUniqueId = $bestPhoto['file_unique_id'] ?? null;
            } elseif (is_array($document)) {
                if ($error = BotOrderMessages::receiptDocumentError($document)) {
                    $bot->sendMessage($chatId, $error, UserBotKeyboard::back());
                    return response()->json(['ok' => true]);
                }
                $fileId = $document['file_id'] ?? null;
                $fileUniqueId = $document['file_unique_id'] ?? null;
            }

            if (!$fileId) {
                $bot->sendMessage($chatId, BotOrderMessages::receiptPrompt(!empty($session->state_data['card_sms_order_id'])), UserBotKeyboard::back());
                return response()->json(['ok' => true]);
            }

            $cardSmsOrderId = (int) ($stateData['card_sms_order_id'] ?? $stateData['card_offer_order_id'] ?? 0);

            $orderPayload = [
                'selected_plan' => $selected,
                'telegram_chat_id' => $chatId,
                'telegram_username' => $session->telegram_username,
                'payment_message_id' =>
                    $stateData['payment_message_id'] ?? null,
            ];

            $registerReceipt = function () use (
                $cardSmsOrderId,
                $setting,
                $session,
                $fileId,
                $fileUniqueId,
                $orderPayload,
                $orderType,
                $selected,
                $trafficGb,
                $amount
            ) {
                if ($cardSmsOrderId > 0) {
                    UserBotSetting::query()->whereKey($setting->id)->lockForUpdate()->firstOrFail();
                    $order = UserBotOrder::query()
                        ->where('id', $cardSmsOrderId)
                        ->where('setting_id', $setting->id)
                        ->where('session_id', $session->id)
                        ->lockForUpdate()
                        ->first();

                    if (!$order) {
                        return [
                            'ok' => false,
                            'state' => 'order_not_found',
                            'order' => null,
                        ];
                    }

                    if (
                        $order->card_sms_paid_at
                        || in_array(
                            $order->status,
                            [
                                'done',
                                'card_processing',
                                'card_retry_pending',
                            ],
                            true
                        )
                    ) {
                        return [
                            'ok' => false,
                            'state' => 'payment_confirmed',
                            'order' => $order->fresh(),
                        ];
                    }

                    if ($order->status === 'pending') {
                        return [
                            'ok' => false,
                            'state' => 'already_submitted',
                            'order' => $order->fresh(),
                        ];
                    }

                    $deadline = $order->offer_receipt_deadline ?? $order->card_sms_expires_at;
                    if (($order->order_type==='store' || $order->offer_id || $order->first_campaign_id || $order->offer_receipt_deadline || $order->requested_email) && $deadline && $deadline->lte(now())
                        && in_array($order->status, ['card_waiting_payment', 'expired'], true)) {
                        if ($order->status === 'card_waiting_payment' && ($order->order_type==='store' || $order->offer_receipt_deadline)) {
                            $order->update(['status' => 'expired']);
                        }
                        return ['ok' => false, 'state' => 'receipt_expired', 'order' => $order];
                    }

                    if ($order->status !== 'card_waiting_payment') {
                        return [
                            'ok' => false,
                            'state' => 'not_approvable',
                            'order' => $order->fresh(),
                        ];
                    }

                    $order->update([
                        'status' => 'pending',
                        'receipt_file_id' => $fileId,
                        'receipt_file_unique_id' =>
                            $fileUniqueId,
                        'receipt_submitted_at' => now(),
                        'payload' => array_merge(
                            $order->payload ?: [],
                            $orderPayload
                        ),
                    ]);

                    return [
                        'ok' => true,
                        'state' => 'receipt_registered',
                        'order' => $order->fresh(),
                    ];
                }

                $order = UserBotOrder::create([
                    'setting_id' => $setting->id,
                    'session_id' => $session->id,
                    'order_type' => $orderType,
                    'order_code' =>
                        $this->generateOrderCode(),
                    'plan_key' =>
                        $selected['plan_key'] ?? null,
                    'account_email' =>
                        $session->account_email,
                    'traffic_gb' => $trafficGb
                        ? (int) $trafficGb
                        : null,
                    'amount' => $amount,
                    'payment_method' => 'card',
                    'status' => 'pending',
                    'receipt_file_id' => $fileId,
                    'receipt_file_unique_id' =>
                        $fileUniqueId,
                    'receipt_submitted_at' => now(),
                    'payload' => $orderPayload,
                ]);

                return [
                    'ok' => true,
                    'state' => 'receipt_registered',
                    'order' => $order,
                ];
            };
            try {
                $receiptResult = DB::transaction($registerReceipt, 3);
            } catch (\DomainException $error) {
                $bot->sendMessage($chatId, '⚠️ '.e($error->getMessage()), UserBotKeyboard::back());
                return response()->json(['ok' => true]);
            }

            if (empty($receiptResult['ok'])) {
                $resultState =
                    $receiptResult['state'] ?? 'failed';

                if ($resultState === 'payment_confirmed') {
                    $this->deletePendingPaymentMessage(
                        $bot,
                        $session
                    );
                }
                if ($resultState === 'receipt_expired') {
                    $session->update(['state' => null, 'state_data' => null]);
                }

                $resultMessage = match ($resultState) {
                    'payment_confirmed' =>
                        "✅ پرداخت شما قبلاً از طریق پیامک بانک تأیید شده است و نیازی به ارسال رسید نیست.",
                    'already_submitted' =>
                        "✅ رسید این سفارش قبلاً ثبت شده است و در حال بررسی است.",
                    'receipt_expired' =>
                        "⏰ مهلت ارسال رسید این سفارش به پایان رسیده است. لطفاً سفارش را دوباره ثبت کنید.",
                    default =>
                        "⚠️ این سفارش دیگر در وضعیت دریافت رسید نیست. لطفاً از منوی خرید دوباره شروع کنید.",
                };

                $bot->sendMessage(
                    $chatId,
                    $resultMessage,
                    $session->is_logged_in
                        ? UserBotKeyboard::forSession($session, $setting)
                        : UserBotKeyboard::guest(
                            (bool) $setting->active_users_only,
                            $isVolumePartner
                                && !$isBothPartner
                        )
                );

                return response()->json(['ok' => true]);
            }

            $order = $receiptResult['order'];

            $this->deletePendingPaymentMessage($bot, $session);

            $orderNo = $this->orderNumber($order);

            $session->update([
                'state' => null,
                'state_data' => null,
            ]);

            $bot->sendMessage(
                $chatId,
                "✅ رسید شما ثبت شد.\n\n🧾 شماره سفارش: <b>{$orderNo}</b>\n⏱ تایید رسید شما ممکن است تا ۳۰ دقیقه زمان ببرد.",
                $session->is_logged_in ? UserBotKeyboard::forSession($session, $setting) : (new BotAccounts($setting,$session))->guestHome($isVolumePartner && !$isBothPartner)
            );

            $caption = app(UserBotOrderDeliveryService::class)->managerReceiptCaption($order, $session);

                if ($setting->owner_telegram_chat_id) {
                    $sent = $bot->sendPhoto(
                        $setting->owner_telegram_chat_id,
                        $fileId,
                        $caption,
                        UserBotKeyboard::approveReject($order->id)
                    );

                    $managerMessageId = data_get($sent, 'result.message_id');

                    if ($managerMessageId) {
                        $payload = $order->payload ?: [];
                        $payload['manager_receipt_chat_id'] = (string) $setting->owner_telegram_chat_id;
                        $payload['manager_receipt_message_id'] = (int) $managerMessageId;

                        $order->payload = $payload;
                        $order->save();
                    }
                }

            return response()->json(['ok' => true]);
        }

        if ($text === '🛒 خرید اکانت') {
            if ($multi && $setting->active_users_only && $session->is_logged_in && (new BotAccounts($setting, $session))->entries()->isEmpty()) {
                $session->update(['is_logged_in' => false]);
            }
            if ((bool) $setting->active_users_only && !$session->is_logged_in) {
                $session->update(['state' => 'waiting_login_link']);

                $bot->sendMessage(
                    $chatId,
                    "🔐 برای خرید اکانت، ابتدا باید وارد شوید.\n\nلینک اکانت خود را ارسال کنید",
                    UserBotKeyboard::back()
                );

                return response()->json(['ok' => true]);
            }

            if ($multi) $session->update(['account_email' => null, 'account_snapshot' => null, 'account_sub_link' => null]);
            $rawPlans = UserBotPlan::orderedForSetting((int) $setting->id)
                ->filter(fn ($p) => UserBotPlan::availableTo($setting, (string) $p->plan_key))
                ->reject(fn ($p) => $this->isTrafficPlanKey((string) $p->plan_key))
                ->values();

            $plans = $rawPlans
                ->reject(fn ($p) => $this->isVolumePlanKey((string) $p->plan_key))
                ->concat(
                    $rawPlans->filter(fn ($p) => $this->isVolumePlanKey((string) $p->plan_key))
                )
                ->values();

            if ($plans->isEmpty()) {
                $bot->sendMessage(
                    $chatId,
                    "⚠️ در حال حاضر هیچ طرح فعالی برای خرید وجود ندارد",
                    $session->is_logged_in ? UserBotKeyboard::forSession($session, $setting) : UserBotKeyboard::guest((bool) $setting->active_users_only, $isVolumePartner && !$isBothPartner)
                );
                return response()->json(['ok' => true]);
            }

            $welcome = FirstPurchase::greeting($setting, $session, $plans);
            $options = BotAccountMessages::serviceOptions($plans->map(fn ($p) => $this->serviceOfBotPlan((string)$p->plan_key))->all());
            if (count($options) > 1) {
                $session->update(['state' => 'buy_select_service', 'state_data' => ['plans' => $plans->map(fn ($p) => [
                    'id' => $p->id, 'plan_key' => $p->plan_key, 'group_name' => $this->groupNameOf($p), 'title' => $p->title,
                    'price' => (int) $p->price, 'description' => $p->description, 'service_type' => $this->serviceOfBotPlan((string) $p->plan_key),
                ])->values()->all()]]);
                $rows = array_values(array_map(fn ($label) => [['text' => $label]], $options));
                $rows[] = [['text' => '⬅️ بازگشت']];
                $bot->sendMessage($chatId, $welcome.'سرویس مورد نظر را انتخاب کنید:', ['keyboard' => $rows, 'resize_keyboard' => true]);
                return response()->json(['ok' => true]);
            }

            $session->update([
                'state' => 'buy_select_group',
                'state_data' => [
                    'plans' => $plans->map(fn ($p) => [
                        'id' => $p->id,
                        'plan_key' => $p->plan_key,
                        'group_name' => $this->groupNameOf($p),
                        'title' => $p->title,
                        'price' => (int) $p->price,
                        'description' => $p->description,
                    ])->values()->all(),
                ],
            ]);

            $bot->sendMessage(
                $chatId,
                $welcome."طرح مورد نظر را انتخاب کنید:",
                $this->planGroupKeyboard($session)
            );

            return response()->json(['ok' => true]);
        }

        if ($text === '📘 راهنمای اتصال' || in_array($session->state, ['help_select_service', 'help_select_platform'], true)) {
            $this->handleConnectionHelp($bot, $setting, $session, $text);
            return response()->json(['ok' => true]);
        }

        if (
            (string) $chatId === (string) $setting->owner_telegram_chat_id
            && $session->state === 'manager'
        ) {
            $bot->sendMessage(
                $chatId,
                "👋 مدیر عزیز\n\n"
                . "هر زمان رسید جدیدی ارسال شود، برای شما نمایش داده می‌شود",
                UserBotKeyboard::manager()
            );

            return response()->json(['ok' => true]);
        }     

        $this->sendHome($bot, $setting, $session);

        return response()->json(['ok' => true]);
    }

    private function handleConnectionHelp(
        UserBotTelegram $bot, UserBotSetting $setting, UserBotSession $session, string $text,
    ): void {
        $chatId = $session->telegram_chat_id;
        if ($setting->active_users_only && !$session->is_logged_in) {
            $session->update(['state' => 'waiting_login_link', 'state_data' => null]);
            $bot->sendMessage(
                $chatId,
                "🔐 برای مشاهده راهنمای اتصال، ابتدا باید وارد شوید.\n\nلینک اکانت خود را ارسال کنید",
                UserBotKeyboard::back(),
            );
            return;
        }

        $services = app(UserBotConnectionGuides::class)->forBot($setting);
        if (!$services) {
            $session->update(['state' => null, 'state_data' => null]);
            $this->sendHome($bot, $setting, $session, 'در حال حاضر راهنمای اتصالی برای سرویس‌های این ربات در دسترس نیست.');
            return;
        }

        if ($text === '📘 راهنمای اتصال') {
            $this->showHelpServices($bot, $session, $services);
            return;
        }

        if ($session->state === 'help_select_service') {
            foreach ($services as $key => $entry) {
                if ($entry['label'] !== $text) continue;
                $session->update(['state' => 'help_select_platform', 'state_data' => ['guide_service' => $key]]);
                $bot->sendMessage($chatId, '📘 لطفاً دستگاه خود را انتخاب کنید:', UserBotKeyboard::helpPlatforms($entry['guides']));
                return;
            }
            $this->showHelpServices($bot, $session, $services);
            return;
        }

        $service = $session->state_data['guide_service'] ?? '';
        $guides = $services[$service]['guides'] ?? [];
        if (!$guides) {
            $this->showHelpServices($bot, $session, $services);
            return;
        }

        $platform = UserBotKeyboard::helpPlatform($text);
        if (!isset($guides[$platform])) {
            $bot->sendMessage($chatId, '⚠️ لطفاً دستگاه را از فهرست انتخاب کنید.', UserBotKeyboard::helpPlatforms($guides));
            return;
        }

        $session->update(['state' => null, 'state_data' => null]);
        $keyboard = $session->is_logged_in
            ? UserBotKeyboard::forSession($session, $setting)
            : UserBotKeyboard::guest((bool) $setting->active_users_only, $this->isVolumePartner($setting) && !$this->isBothPartner($setting));
        $this->sendLongHelpMessage($bot, $chatId, $guides[$platform], $keyboard);
    }

    private function showHelpServices(UserBotTelegram $bot, UserBotSession $session, array $services): void
    {
        $session->update(['state' => 'help_select_service', 'state_data' => null]);
        $bot->sendMessage($session->telegram_chat_id, '📘 لطفاً سرویس خود را انتخاب کنید:', UserBotKeyboard::helpServices($services));
    }

    private function serviceOfBotPlan(string $key): string {
        $groupId=UserBotPlan::groupId($key);
        $q=DB::table('panel_plan as pp')->join('v2_plan as p','p.id','=','pp.v2_plan_id')
            ->where('pp.plan_key',UserBotPlan::normalizedKey($key));
        if($groupId) $q->where('pp.tariff_group_id',$groupId);
        else $q->join('panel_tariff_groups as g','g.id','=','pp.tariff_group_id')->where('g.is_default',1)->where('g.group_type','time');
        return $q->value('p.service_type')??'v2ray';
    }

    private function isTrafficPlanKey(string $key): bool
    {
        return $key === 'traffic_gig'
            || (bool) preg_match('/^\d+_(gig|traffic_gig)$/', $key);
    }

    private function isTestPlan($plan): bool
    {
        return str_contains((string) $plan->plan_key, '_test')
            || str_contains((string) $plan->plan_key, 'test')
            || str_contains((string) $plan->title, 'تست');
    }

    private function selectedPlanReady(UserBotTelegram $bot, UserBotSetting $setting, UserBotSession $session, string|int $chatId): bool
    {
        $key = (string) ($session->state_data['selected_plan']['plan_key'] ?? '');
        if (($session->state_data['order_type'] ?? '') === 'store') {
            if (\App\Services\Store\Store::quote($setting,$session->state_data)) return true;
            $bot->sendMessage($chatId,'⚠️ قیمت یا موجودی محصول تغییر کرده است. دوباره انتخاب کنید.',UserBotKeyboard::back());
            return false;
        }
        if (($session->state_data['order_type'] ?? '') === 'buy_traffic') {
            $account = DB::table('v2_user')->where('email', $session->account_email)->first();
            $plan = $account ? DB::table('v2_plan')->find($account->plan_id) : null;
            if ($plan && \App\Services\SubscriptionServiceType::available($plan)) return true;
        } elseif ($key !== '' && UserBotPlan::availableTo($setting, $key)) {
            return true;
        }
        $bot->sendMessage($chatId, '⚠️ سرویس انتخاب‌شده در حال حاضر آماده فروش نیست.\n\nلطفاً طرح یا سرویس دیگری انتخاب کنید.', UserBotKeyboard::back());
        return false;
    }

    private function planGroupKeyboard(UserBotSession $session): array
    {
        $data = $session->state_data ?: [];
        $showAccountDetails = in_array($session->state, ['buy_select_group', 'renew_select_group'], true);
        if ($showAccountDetails) {
            $processor = app(UserBotOrderProcessor::class);
            $plans = $data['plans'] ?? [];
            $bindings = array_map(fn ($plan) => $processor->parsePlanKey((string) $plan['plan_key']), $plans);
            $limits = app(TariffConnectionPolicy::class)->limitsForGroups(array_unique(array_column($bindings, 0)));
            foreach ($bindings as $index => [$group, $key]) {
                $key = $key === '1m_noexp' ? '1m' : $key;
                if (array_key_exists($key, $limits[$group] ?? [])) {
                    $plans[$index]['connection_limit'] = $limits[$group][$key];
                }
            }
            $data['plans'] = $plans;
        }
        $data['group_options'] = UserBotPlanGroups::options($data['plans'] ?? [], showSingleDuration: $showAccountDetails);
        $session->update(['state_data' => $data]);
        return UserBotKeyboard::planGroups(array_keys($data['group_options']));
    }

    private function groupNameOf($plan): string
    {
        return UserBotPlanGroups::displayName((string) ($plan->group_name ?: 'طرح پیشفرض'));
    }

    private function formatUsername(?string $email): string
    {
        if (!$email) {
            return '';
        }

        $name = str_replace('@', '-', $email);
        $name = str_replace('.com', '', $name);

        return $name;
    }    

    private function planFullTitle(array $plan): string
    {
        $title = trim((string)($plan['title'] ?? ''));
        $group = UserBotPlanGroups::displayName((string) ($plan['group_name'] ?? ''));
        $planKey = trim((string)($plan['plan_key'] ?? ''));

        if (
            str_contains($planKey, 'test') ||
            str_contains($title, 'تست')
        ) {
            return $title ?: 'اکانت تست';
        }

        if ($this->isVolumePlanKey($planKey)) {
            if ($group && $group !== 'طرح پیشفرض') {
                return $group;
            }

            return $title ?: 'اکانت حجمی یک ماهه';
        }

        if ($group && $group !== 'طرح پیشفرض') {
            return trim($title . ' ' . $group);
        }

        return $title ?: '-';
    }

    private function isVolumePlanKey(string $key): bool
    {
        return $key === 'volume_gig'
            || (bool) preg_match('/^\d+_volume_gig$/', $key);
    }

    private function isLoggedInVolumeAccount(UserBotSession $session): bool
    {
        return $this->isSnapshotVolumeAccount($session->account_snapshot ?: []);
    }

    private function isSnapshotVolumeAccount(array $snapshot): bool
    {
        if ((string)($snapshot['account_group_type'] ?? '') === 'volume') {
            return true;
        }

        $planId = (int)($snapshot['plan_id'] ?? 0);

        if ($planId <= 0) {
            return false;
        }

        return DB::table('panel_plan as p')
            ->join('panel_tariff_groups as g', 'g.id', '=', 'p.tariff_group_id')
            ->where('p.plan_key', 'volume_gig')
            ->where('p.v2_plan_id', $planId)
            ->where('p.enable', 1)
            ->where('g.group_type', 'volume')
            ->where('g.enable', 1)
            ->exists();
    }

    private function blockExpiredTimeAccountTrafficPurchase(
        UserBotTelegram $bot,
        UserBotSetting $setting,
        UserBotSession $session,
        string|int $chatId
    ): bool {
        if (!$session->is_logged_in) {
            return false;
        }

        $resolved = app(UserBotAccountResolver::class)->findCurrent(
            $setting,
            $session->account_sub_link
        );

        if (!$resolved) {
            $session->update([
                'is_logged_in' => false,
                'account_email' => null,
                'account_sub_link' => null,
                'account_snapshot' => null,
                'state' => 'waiting_login_link',
                'state_data' => null,
            ]);

            $bot->sendMessage(
                $chatId,
                "⛔ دسترسی غیرمجاز\n\nلطفاً دوباره لینک اکانت خود را ارسال کنید",
                UserBotKeyboard::back()
            );

            return true;
        }

        $snapshot = is_array($resolved['snapshot'] ?? null)
            ? $resolved['snapshot']
            : [];

        $session->update([
            'account_email' => $resolved['email'] ?? $session->account_email,
            'account_sub_link' => $resolved['sub_link'] ?? $session->account_sub_link,
            'account_snapshot' => $snapshot,
        ]);

        $stateData = $session->state_data ?: [];
        $selected = $session->state === 'traffic_waiting_gb'
            ? ($stateData['traffic_plan'] ?? null)
            : (($stateData['order_type'] ?? null) === 'buy_traffic'
                ? ($stateData['selected_plan'] ?? null)
                : null);

        if (is_array($selected) && !app(\App\Services\UserBot\UserBotTrafficPricing::class)->matchesAccount(
            (object) $snapshot,
            (string) ($selected['plan_key'] ?? '')
        )) {
            $session->update(['state' => null, 'state_data' => null]);
            $bot->sendMessage(
                $chatId,
                '⚠️ طرح اکانت با تعرفه انتخاب‌شده مطابقت ندارد؛ خرید ترافیک را دوباره شروع کنید',
                UserBotKeyboard::forSession($session, $setting)
            );
            return true;
        }

        if ($this->isSnapshotVolumeAccount($snapshot)) {
            return false;
        }

        if (\App\Services\SubscriptionValidity::unexpired($snapshot['expired_at'] ?? null)) {
            return false;
        }

        $session->update([
            'state' => null,
            'state_data' => null,
        ]);

        $bot->sendMessage(
            $chatId,
            "⛔️ اکانت شما منقضی شده است.\n\n"
            . "امکان خرید ترافیک اضافه برای اکانت منقضی‌شده وجود ندارد.\n"
            . "برای فعال‌سازی مجدد اکانت، از گزینه «🔄 تمدید اکانت» استفاده کنید.",
            UserBotKeyboard::forSession($session, $setting)
        );

        return true;
    }

    private function isVolumePartner(UserBotSetting $setting): bool
    {
        return DB::table('panel_users')
            ->where('id', $setting->owner_id)
            ->value('partner_plan_type') === 'volume';
    }

    private function isBothPartner(UserBotSetting $setting): bool
    {
        return DB::table('panel_users')
            ->where('id', $setting->owner_id)
            ->value('partner_plan_type') === 'both';
    }

    private function isVolumeOrder(UserBotOrder $order): bool
    {
        $payload = $order->payload ?: [];
        $selected = $payload['selected_plan'] ?? [];

        return $this->isVolumePlanKey((string) $order->plan_key)
            || $this->isVolumePlanKey((string) ($selected['plan_key'] ?? ''));
    }

    private function formatTimestamp($timestamp): string
    {
        $timestamp = (int) $timestamp;

        if ($timestamp <= 0) {
            return '-';
        }

        return JalaliDateFormatter::forTelegram($timestamp, 'H:i d-m-Y', '-');
    }

    private function formatTrafficBytes($bytes): string
    {
        if ($bytes === null || $bytes === '') {
            return '-';
        }

        $gb = abs((int) $bytes) / 1024 / 1024 / 1024;

        return rtrim(rtrim(number_format($gb, 2), '0'), '.') . ' گیگ';
    }

    private function resendPendingUserBotOrders(UserBotTelegram $bot, UserBotSetting $setting, string|int $chatId): void
    {
        $orders = UserBotOrder::where('setting_id', $setting->id)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get();

        if ($orders->isEmpty()) {
            $bot->sendMessage(
                $chatId,
                "✅ کلیه رسیدها بررسی شده است",
                UserBotKeyboard::manager()
            );
            return;
        }

        foreach ($orders as $order) {
            $session = UserBotSession::find($order->session_id);
            $payload = $order->payload ?: [];
            $selected = $payload['selected_plan'] ?? [];

            $orderNo = $this->orderNumber($order);

            $caption = app(UserBotOrderDeliveryService::class)->managerReceiptCaption($order, $session, 'رسید پرداخت بررسی‌ نشده');

            if ($order->receipt_file_id) {
                $bot->sendPhoto(
                    $chatId,
                    (string) $order->receipt_file_id,
                    $caption,
                    UserBotKeyboard::approveReject($order->id)
                );
            } else {
                $bot->sendMessage(
                    $chatId,
                    $caption,
                    UserBotKeyboard::approveReject($order->id)
                );
            }
        }
    }

    private function expirePendingCardSmsOrder(
        UserBotSession $session
    ): void {
        $stateData = $session->state_data ?: [];

        $orderId = (int) (
            $stateData['card_sms_order_id'] ?? $stateData['card_offer_order_id'] ?? 0
        );

        if ($orderId <= 0) {
            return;
        }

        DB::transaction(function () use ($orderId, $session) {
            $order = UserBotOrder::where('setting_id',$session->setting_id)->where('session_id',$session->id)
                ->where('status','card_waiting_payment')->lockForUpdate()->find($orderId);
            $order?->update(['status'=>'expired','card_sms_match_key'=>null]);
        },3);
    }

    private function deletePendingPaymentMessage(UserBotTelegram $bot, UserBotSession $session): void
    {
        $stateData = $session->state_data ?: [];
        $paymentMessageId = $stateData['payment_message_id'] ?? null;

        if (!$paymentMessageId) {
            return;
        }

        try {
            $bot->deleteMessage($session->telegram_chat_id, $paymentMessageId);
        } catch (\Throwable $e) {
            //
        }
    }

    private function deleteBuyerPaymentMessage(UserBotTelegram $bot, UserBotOrder $order): void
    {
        $payload = $order->payload ?: [];

        $buyerChatId = $payload['telegram_chat_id'] ?? null;
        $paymentMessageId = $payload['payment_message_id'] ?? null;

        if (!$buyerChatId || !$paymentMessageId) {
            return;
        }

        try {
            $bot->deleteMessage($buyerChatId, $paymentMessageId);
        } catch (\Throwable $e) {
            // اگر تلگرام اجازه حذف نداد یا پیام قبلاً حذف شده بود، روند تایید/رد نباید خراب شود.
        }
    }

    private function frequentlyAskedQuestionsMenuText(): string
    {
        return app(\App\Services\UserBot\GlobalUserBotFaq::class)->active()->isEmpty()
            ? "❓ در حال حاضر پرسش و پاسخی ثبت نشده است."
            : "❓ <b>سوالات متداول</b>\n\nسؤال موردنظر خود را انتخاب کنید:";
    }


    private function sendLongHelpMessage(UserBotTelegram $bot, string|int $chatId, string $text, array $keyboard): void
    {
        $text = trim($text);

        if ($text === '') {
            $bot->sendMessage($chatId, '⚠️ راهنمایی برای این سیستم‌عامل ثبت نشده است', $keyboard);
            return;
        }

        $chunks = $this->splitLongText($text, 3500);

        foreach ($chunks as $index => $chunk) {

            $message =
                ($index === 0
                    ? "📘 راهنمای اتصال\n\n"
                    : "📘 ادامه راهنمای اتصال\n\n")
                . $chunk;

            $bot->sendPlainMessage(
                $chatId,
                $message,
                $index === count($chunks) - 1 ? $keyboard : null
            );
        }
    }

    private function splitLongText(string $text, int $limit = 3500): array
    {
        $text = trim($text);

        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return [$text];
        }

        $chunks = [];
        $lines = preg_split("/\r\n|\n|\r/u", $text);
        $current = '';

        foreach ($lines as $line) {
            $candidate = $current === '' ? $line : $current . "\n" . $line;

            if (mb_strlen($candidate, 'UTF-8') <= $limit) {
                $current = $candidate;
                continue;
            }

            if ($current !== '') {
                $chunks[] = $current;
                $current = '';
            }

            while (mb_strlen($line, 'UTF-8') > $limit) {
                $chunks[] = mb_substr($line, 0, $limit, 'UTF-8');
                $line = mb_substr($line, $limit, null, 'UTF-8');
            }

            $current = $line;
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    private function shouldBlockForChannelJoin(UserBotSetting $setting, UserBotSession $session, &$unknown): bool
    {
        $unknown=false;
        if (!$setting->force_channel_join_enabled) {
            return false;
        }

        if (blank($setting->force_channel_join_chat)) {
            return false;
        }

        if (
            (string) $session->telegram_chat_id === (string) $setting->owner_telegram_chat_id
            && $session->state === 'manager'
        ) {
            return false;
        }

        $joined=$this->isUserJoinedChannel($setting,$session);
        $unknown=$joined===null;
        return !$joined;
    }

    private function channelUnavailable(UserBotTelegram $bot,UserBotSetting $setting,UserBotSession $session): void
    {
        $bot->sendMessage($session->telegram_chat_id,'⚠️ در حال حاضر امکان بررسی عضویت در کانال وجود ندارد. لطفاً کمی بعد دوباره تلاش کنید.',
            ['inline_keyboard'=>[[['text'=>'🔄 بررسی مجدد عضویت','callback_data'=>'channel_retry']]]]);
        if ($setting->owner_telegram_chat_id && Cache::add('growth:channel-warning:'.$setting->id,1,1800)) {
            try {
                $bot->sendMessage($setting->owner_telegram_chat_id,'⚠️ بررسی عضویت کاربران در کانال امکان‌پذیر نیست. لطفاً تنظیمات کانال و دسترسی مدیریت ربات را بررسی کنید.');
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('growth.channel_warning',['setting'=>$setting->id]);
            }
        }
    }

    private function isUserJoinedChannel(UserBotSetting $setting, UserBotSession $session): ?bool
    {
        return \App\Services\Growth\ReferralRewards::membership($setting, $setting->force_channel_join_chat,
            (int) ($session->telegram_user_id ?: $session->telegram_chat_id));
    }

    private function sendForceChannelJoinMessage(UserBotTelegram $bot, UserBotSetting $setting, UserBotSession $session): void
    {
        $bot->sendMessage(
            $session->telegram_chat_id,
            "🔒 برای استفاده از ربات ابتدا باید عضو کانال شوید",
            UserBotKeyboard::forceChannelJoin((string) $setting->force_channel_join_chat)
        );
    }

    private function sendHome(UserBotTelegram $bot, UserBotSetting $setting, UserBotSession $session, ?string $message = null): void
    {
        $isVolumePartner = $this->isVolumePartner($setting);
        $isBothPartner = $this->isBothPartner($setting);

        if (
            (string) $session->telegram_chat_id === (string) $setting->owner_telegram_chat_id
            && $session->state === 'manager'
        ) {
            $bot->sendMessage(
                $session->telegram_chat_id,
                "👋 مدیر عزیز\n\nهر زمان رسید جدیدی ارسال شود، برای شما نمایش داده می‌شود",
                UserBotKeyboard::manager()
            );

            return;
        }

        $accounts = new BotAccounts($setting, $session);
        if (Schema::hasTable('user_bot_accounts') && !$session->is_logged_in && $accounts->links()->exists()) {
            $session->update(['is_logged_in' => true]);
        }
        $keyboard = $session->is_logged_in
            ? UserBotKeyboard::forSession($session, $setting)
            : $accounts->guestHome($isVolumePartner && !$isBothPartner);

        $text = $session->is_logged_in
            ? "✅ برای استفاده از ربات یکی از گزینه‌های زیر را انتخاب کنید"
            : "👋 خوش آمدید\nبرای استفاده از ربات، یکی از گزینه‌های زیر را انتخاب کنید";

        $bot->sendMessage($session->telegram_chat_id, $message ?? $text, $keyboard);
    }

    private function generateOrderCode(): string
    {
        do {
            $code = (string) random_int(100000, 999999);
        } while (UserBotOrder::where('order_code', $code)->exists());

        return $code;
    }

    private function orderNumber(UserBotOrder $order): string
    {
        return $order->order_code ?: (string) $order->id;
    }  
    
    private function normalizePositiveInt(string $text): int
    {
        $text = trim($text);

        $persian = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        $arabic  = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $latin   = ['0','1','2','3','4','5','6','7','8','9'];

        $text = str_replace($persian, $latin, $text);
        $text = str_replace($arabic, $latin, $text);

        if (!preg_match('/^\d+$/', $text)) {
            return 0;
        }

        return max(0, (int) $text);
    }

    private function askUsername(UserBotTelegram $bot, string|int $chatId, string $text = BotUsername::ASK): void
    {
        $bot->sendMessage($chatId, $text, UserBotKeyboard::reply([[BotUsername::AUTO], [BotAccounts::BACK]]));
    }

    private function requestedName(?string $email): string
    {
        return '👤 نام کاربری: '.($email ? '<code>'.e($this->formatUsername($email)).'</code>' : 'خودکار');
    }

    private function startAccountPurchasePayment(
        UserBotTelegram $bot, UserBotSetting $setting, UserBotSession $session, string|int $chatId, array $selected, ?int $gb = null
    ): void {
        $data = ['order_type' => 'buy_account', 'selected_plan' => $selected,
            'amount' => (int) $selected['price'] * ($gb ?? 1), 'traffic_gb' => $gb];

        if (Schema::hasTable('user_bot_accounts')) {
            $data['previous_state'] = $session->state;
            $data['previous_data'] = $session->state_data;
            $session->update(['state' => 'buy_username', 'state_data' => $data]);
            $this->askUsername($bot, $chatId);
            return;
        }

        $session->update([
            'state' => 'buy_select_payment_method',
            'state_data' => $this->withOfferQuote($setting, $session, $data),
        ]);
        $this->sendPaymentMethodSelection($bot, $setting, $session, $chatId);
    }

    private function withOfferQuote(UserBotSetting $setting, UserBotSession $session, array $data, ?string $code = null): array
    {
        $quote = app(UserBotOffers::class)->quote($setting, $session, $data['selected_plan']['plan_key'],
            (int) ($data['traffic_gb'] ?? 1), $code, $data['order_type'] ?? null);
        $data['amount'] = $quote['amount'] ?? ((int) $data['selected_plan']['price'] * (int) ($data['traffic_gb'] ?? 1));
        if ($quote !== null || array_key_exists('offer_quote', $data)) {
            $data['offer_quote'] = $quote;
        }
        $data['offer_code'] = !empty($quote['uses_code']) ? $code : null;
        return $data;
    }

    private function refreshOfferQuote(UserBotTelegram $bot, UserBotSetting $setting, UserBotSession $session, string|int $chatId): void
    {
        $previous = $session->state_data ?? [];
        $data = $this->withOfferQuote($setting, $session, $previous, $previous['offer_code'] ?? null);
        $notice = match (true) {
            !empty($previous['offer_quote']['first_campaign_id']) && empty($data['offer_quote']['first_campaign_id'])
                => '⚠️ تخفیف اولین خرید دیگر برای این سفارش قابل استفاده نیست',
            !empty($previous['offer_quote']['id']) && empty($data['offer_quote']['id']) => '⚠️ این جشنواره دیگر قابل استفاده نیست.',
            (int) ($previous['amount'] ?? 0) !== (int) $data['amount'] => '⚠️ مبلغ پرداخت به‌روز شد.',
            default => '',
        };
        $session->update(['state' => 'buy_select_payment_method', 'state_data' => $data]);
        $this->sendPaymentMethodSelection($bot, $setting, $session, $chatId, $notice);
    }

    private function createReservedCardOrder(UserBotSetting $setting, UserBotSession $session, array $data): ?UserBotOrder
    {
        return DB::transaction(function () use ($setting, $session, $data) {
            UserBotSetting::query()->whereKey($setting->id)->lockForUpdate()->firstOrFail();
            $existing = UserBotOrder::query()->where('setting_id', $setting->id)->where('session_id', $session->id)
                ->where('status', 'card_waiting_payment')->where('offer_receipt_deadline', '>', now())
                ->where('order_type', $data['order_type'])->where('account_email', in_array($data['order_type'],['buy_account','store'],true) ? null : $session->account_email)
                ->latest('id')->first();
            if ($existing && (string) $existing->requested_email === strtolower($data['requested_email'] ?? '')
                && $existing->first_campaign_id === ($data['offer_quote']['first_campaign_id'] ?? null)
                && $existing->offer_id === ($data['offer_quote']['id'] ?? null)
                && $existing->plan_key === $data['selected_plan']['plan_key']
                && $existing->amount === (int) $data['amount'] && $existing->traffic_gb === $data['traffic_gb']) {
                return $existing;
            }
            $offer = app(UserBotOffers::class)->confirm($setting, $session, $data, [
                'selected_plan' => $data['selected_plan'],
                'telegram_chat_id' => $session->telegram_chat_id,
                'telegram_username' => $session->telegram_username,
            ]);
            if ($data['order_type'] !== 'store' && empty($offer['offer_id']) && empty($offer['first_campaign_id']) && empty($data['requested_email'])
                && !\App\Services\WireGuardCapacity::plan((string) $data['selected_plan']['plan_key'])) {
                return null;
            }
            return UserBotOrder::create($offer + [
                'setting_id' => $setting->id,
                'session_id' => $session->id,
                'order_type' => $data['order_type'],
                'order_code' => $this->generateOrderCode(),
                'plan_key' => $data['selected_plan']['plan_key'],
                ...isset($data['requested_email']) ? ['requested_email' => $data['requested_email']] : [],
                'account_email' => $data['order_type']==='store' ? null : $session->account_email,
                'traffic_gb' => $data['traffic_gb'],
                'amount' => $data['amount'],
                'payment_method' => 'card',
                'status' => 'card_waiting_payment',
                'offer_receipt_deadline' => now()->addMinutes(30),
            ]);
        }, 3);
    }

    private function sendPaymentMethodSelection(
        UserBotTelegram $bot, UserBotSetting $setting, UserBotSession $session, string|int $chatId, string $notice = ''
    ): void {
        $data = $session->state_data ?? [];
        $quote = $data['offer_quote'] ?? null;
        if (array_key_exists('offer_quote', $data) && $quote === null) {
            $session->update(['state' => null, 'state_data' => null]);
            $action = $data['order_type'] === 'renew_account' ? 'تمدید' : 'خرید';
            $bot->sendMessage($chatId, "⚠️ این تعرفه دیگر برای {$action} فعال نیست.", UserBotKeyboard::back());
            return;
        }
        if (!$this->selectedPlanReady($bot, $setting, $session, $chatId)) return;
        $cardEnabled = (bool) $setting->card_payment_enabled;
        $cryptoEnabled = (bool) $setting->crypto_payment_enabled
            && $this->activeUserBotCryptoOptions($setting)->isNotEmpty();

        if (!$cardEnabled && !$cryptoEnabled) {
            $bot->sendMessage($chatId, "⛔ در حال حاضر هیچ روش پرداختی فعال نیست", UserBotKeyboard::back());
            return;
        }

        if (!empty($quote['has_code']) && empty($data['offer_step_done']) && empty($data['offer_code'])
            && in_array($data['order_type']??'', ['buy_account','renew_account'], true)) {
            $session->update(['state'=>'buy_waiting_offer_code']);
            $bot->sendMessage($chatId, ($notice ? $notice."\n\n" : '').'🏷 لطفاً کد تخفیف را وارد کنید', UserBotKeyboard::offerCode());
            return;
        }
        $message = $notice ? $notice."\n\n" : '';
        if (($data['order_type'] ?? '') === 'store') {
            $message .= $this->buildUserBotOrderSummaryText($session,'store',$data['selected_plan'],null,(int)$data['amount'],'💰 مبلغ قابل پرداخت')."\n\n";
        } elseif (array_key_exists('requested_email', $data)) {
            $message .= $this->requestedName($data['requested_email'])."\n\n";
        } elseif (($data['order_type'] ?? '') !== 'buy_account' && $session->account_email && !empty($session->account_snapshot)) {
            $message .= BotAccountMessages::userRow((object) $session->account_snapshot)."\n\n";
        }
        if (isset($quote['first_campaign_id'])) {
            $percent = \App\Support\JalaliDateFormatter::persianDigits((string)$quote['percent']);
            $message .= "🎁 <b>تخفیف اولین خرید</b>\n"
                .'قیمت عادی: '.BotAccountMessages::money($quote['base'])."\n"
                ."تخفیف ({$percent}٪): ".BotAccountMessages::money($quote['base'] - $quote['amount'])."\n"
                .'مبلغ قابل پرداخت: <b>'.BotAccountMessages::money($quote['amount'])."</b>\n\n";
        } elseif (!empty($quote['id'])) {
            $title = preg_match('/^جشنواره(?:\s|ٔ|‌|$)/u', $quote['title']) ? $quote['title'] : 'جشنوارهٔ '.$quote['title'];
            $message .= '🏷 <b>'.e($title)."</b>\n"
                .'قیمت عادی: '.BotAccountMessages::money($quote['base'])."\n"
                .'قیمت جشنواره: <b>'.BotAccountMessages::money($quote['amount'])."</b>\n\n";
        } elseif ($quote) {
            $message .= 'مبلغ قابل پرداخت: <b>'.BotAccountMessages::money($quote['amount'])."</b>\n\n";
        }

        $bot->sendMessage(
            $chatId,
            $message.'💳 لطفاً روش پرداخت را انتخاب کنید'.(($data['order_type'] ?? '') === 'store' ? '' : '.'),
            UserBotKeyboard::paymentMethods($cardEnabled, $cryptoEnabled)
        );
    }

    private function buildUserBotOrderSummaryText(UserBotSession $session, string $orderType, array $selected, ?int $trafficGb, int $amount, ?string $amountLabel, ?UserBotOrder $order = null): string
    {
        if ($orderType==='store') {
            return BotAccountMessages::lines([
                "🛍 <b>خرید محصول</b>\n",
                '📦 محصول: <b>'.e($selected['title']).'</b>',
                ($selected['kind']??'')==='support' ? '💬 تحویل از طریق پشتیبانی' : '',
                !empty($selected['description']) ? '📝 '.e($selected['description']) : '',
                $amountLabel ? "\n{$amountLabel}: <b>".BotAccountMessages::money($amount).'</b>' : '',
            ]);
        }
        $isVolumeTraffic = $orderType === 'buy_traffic'
            && $this->isVolumePlanKey((string) ($selected['plan_key'] ?? ''));

        $title = match ($orderType) {
            'renew_account' => '🔄 <b>تمدید اکانت</b>',
            'buy_traffic' => '➕ <b>خرید ترافیک اضافه</b>',
            default => '🛒 <b>خرید اکانت</b>',
        };
        $email = $order ? $order->account_email : $session->account_email;
        $account = $orderType !== 'buy_account' && $email ? DB::table('v2_user')->where('email', $email)->first() : null;
        $selection = BotOrderMessages::selection((string) ($selected['plan_key'] ?? ''), $account);
        $service = $orderType === 'buy_traffic' && $account ? BotAccountMessages::service($account) : $selection['service'];
        $text = BotAccountMessages::lines([
            $title."\n", BotAccountMessages::serviceRow($service),
            $orderType === 'buy_account' ? $this->requestedName($order ? $order->requested_email : ($session->state_data['requested_email'] ?? null))
                : ($account ? BotAccountMessages::userRow($account) : ''),
            BotAccountMessages::planRow('🧩 طرح', $orderType === 'buy_traffic' && $account
                ? ((string) ($account->account_plan_name ?? '') ?: $this->planFullTitle($selected))
                : $this->planFullTitle($selected)),
            $orderType !== 'buy_traffic' && $selection['limit'] !== '' ? '🔒 محدودیت اتصال: <b>'.$selection['limit'].'</b>' : '',
            $trafficGb && $orderType === 'buy_traffic' ? '📊 ترافیک اضافه: <b>'.BotAccountMessages::display((string) $trafficGb).' گیگابایت</b>' : '',
            !empty($selected['description']) ? '📝 '.e($selected['description']) : '',
        ])."\n";

        if ($orderType === 'renew_account' || $isVolumeTraffic) {
            if ($account) {
                $policy = app(\App\Services\SubscriptionReservationService::class);
                $mode = (int) \App\Services\RuntimeSetting::get('renew_order_event_id', 2);
                $notice = $policy->smartDnsRenewalNotice($account) ?? ($policy->ended($account)
                    ? 'طرح جدید همان لحظه با ترافیک مصرفی صفر و اعتبار جدید فعال می‌شود.'
                    : (!$policy->periodic($account)
                        ? 'طرح جدید رزرو می‌شود و پس از پایان ترافیک یا اعتبار طرح فعلی فعال خواهد شد. اعتبار از زمان فعال‌سازی محاسبه می‌شود.'
                        : match ($mode) {
                            2 => 'طرح جدید رزرو می‌شود و پس از پایان کل اعتبار طرح فعلی فعال خواهد شد.',
                            3 => 'طرح جدید رزرو می‌شود و ترافیک مصرفی فعلی همان لحظه بازنشانی می‌شود. طرح رزرو پس از پایان کل اعتبار طرح فعلی فعال خواهد شد.',
                            1 => 'تمدید همان لحظه اعمال و ترافیک مصرفی فعلی بازنشانی می‌شود.',
                            default => 'تمدید همان لحظه اعمال می‌شود و ترافیک مصرفی فعلی حفظ خواهد شد. اگر مصرف قبلی از سقف طرح جدید بیشتر باشد، اکانت به‌دلیل پایان ترافیک قابل استفاده نخواهد بود.',
                        }));
                $text .= "\n⚠️ ".$notice."\n";
            }
        } elseif ($orderType === 'buy_traffic') {
            $text .= "\n⚠️ ترافیک اضافه تابع زمان بازنشانی طرح فعلی است و باعث تمدید اعتبار اکانت نمی‌شود.\n";
        }

        if ($amountLabel !== null) {
            $text .= "\n{$amountLabel}: <b>".BotAccountMessages::money($amount).'</b>';
        }

        return $text;
    }

    private function sendCardPaymentMessage(
        UserBotTelegram $bot,
        UserBotSetting $setting,
        UserBotSession $session
    ): void {
        $stateData = $session->state_data ?: [];
        $selected = $stateData['selected_plan'] ?? [];
        $amount = (int) (
            $stateData['amount'] ?? 0
        );

        $trafficGb =
            $stateData['traffic_gb']
            ?? null;

        $orderType =
            $stateData['order_type']
            ?? 'buy_account';

        $cardSmsPayableAmount = (int) (
            $stateData[
                'card_sms_payable_amount'
            ] ?? 0
        );

        $text = $this
            ->buildUserBotOrderSummaryText(
                $session,
                (string) $orderType,
                is_array($selected)
                    ? $selected
                    : [],
                $trafficGb
                    ? (int) $trafficGb
                    : null,
                $amount,
                $cardSmsPayableAmount > 0 ? null : '💰 مبلغ قابل پرداخت'
            );

        if ($cardSmsPayableAmount > 0) {
            $text = rtrim($text)."\n\n━━━━━━━━━━━━━━━\n\n".BotOrderMessages::instantPayment($cardSmsPayableAmount);
        } elseif (!empty($stateData['offer_quote']['id'])) {
            $text .= "\n\n⏳ سهمیه این سفارش تا پایان مهلت ۳۰ دقیقه‌ای پرداخت رزرو است. اگر کارت‌به‌کارت را دستی انجام دادید، رسید را در همین مهلت بفرستید.";
        } elseif (!empty($stateData['card_offer_order_id'])) {
            $text .= "\n\n⏳ مهلت پرداخت و ارسال رسید ۳۰ دقیقه است.";
        }

        $text .=
            "\n\n━━━━━━━━━━━━━━━\n\n"
            . "💳 شماره کارت:\n"
            . "<code>".e($setting->card_number)."</code>\n\n"
            . "👤 به نام: "
            . "<b>".e($setting->card_holder)."</b>";

        if ($cardSmsPayableAmount > 0) {
            $text .= !empty($stateData['offer_quote']['id'])
                ? "\n\n⏳ مهلت پرداخت و رزرو سهمیه جشنواره: <b>۳۰ دقیقه</b>"
                : "\n\n⏳ مهلت پرداخت: <b>۳۰ دقیقه</b>";
            $text .= "\n\n━━━━━━━━━━━━━━━\n\n"
                . "✅ با واریز مبلغ دقیق، نیازی به ارسال رسید نیست و پرداخت شما به‌صورت خودکار تأیید می‌شود.\n\n"
                . "⚠️ اگر تا ۵ دقیقه پس از پرداخت، سفارش شما تأیید نشد، تصویر رسید را ارسال کنید.";
        } else {
            $text .=
                "\n\n━━━━━━━━━━━━━━━\n\n"
                . "⏱ تأیید رسید شما ممکن است تا ۳۰ دقیقه زمان ببرد.\n\n"
                . "لطفاً تصویر رسید پرداخت را ارسال کنید.";
        }

        $paymentMessage = $bot->sendMessage(
            $session->telegram_chat_id,
            $text,
            UserBotKeyboard::back()
        );

        $paymentMessageId = data_get(
            $paymentMessage,
            'result.message_id'
        );

        $stateData['payment_message_id'] =
            $paymentMessageId;

        $session->update([
            'state_data' => $stateData,
        ]);

        $cardSmsOrderId = (int) (
            $stateData['card_sms_order_id'] ?? $stateData['card_offer_order_id'] ?? 0
        );

        if (
            $cardSmsOrderId > 0
            && $paymentMessageId
        ) {
            $order = UserBotOrder::query()
                ->where(
                    'id',
                    $cardSmsOrderId
                )
                ->where(
                    'setting_id',
                    $setting->id
                )
                ->where(
                    'session_id',
                    $session->id
                )
                ->where(
                    'status',
                    'card_waiting_payment'
                )
                ->first();

            if ($order) {
                $payload =
                    $order->payload
                    ?: [];

                $payload[
                    'payment_message_id'
                ] = (int) $paymentMessageId;

                $order->payload = $payload;
                $order->save();
            }
        }
    }

    private function finalUserBotCryptoOrderMessage(string $status): ?string
    {
        return match ($status) {
            'done' => "✅ این سفارش قبلاً با موفقیت پرداخت و تأیید شده است.",
            'expired' => "⏰ مهلت پرداخت این سفارش به پایان رسیده است.",
            'cancelled' => "❌ این سفارش قبلاً لغو شده است.",
            'failed', 'invalid' => "⚠️ این سفارش قابل پردازش نیست.",
            default => null,
        };
    }

    private function activeUserBotCryptoOptions(UserBotSetting $setting)
    {
        if (!(bool) $setting->crypto_payment_enabled) {
            return collect();
        }

        return CryptoPaymentOption::query()
            ->where('context', 'user_bot')
            ->where('owner_type', $setting->owner_type)
            ->where('owner_id', $setting->owner_id)
            ->where('enabled', true)
            ->whereNotNull('wallet_address')
            ->where('wallet_address', '!=', '')
            ->orderBy('sort_order')
            ->get();
    }

    private function detectUserBotCryptoOptionFromText(UserBotSetting $setting, string $text): ?CryptoPaymentOption
    {
        $clean = trim(str_replace('💲', '', $text));

        foreach ($this->activeUserBotCryptoOptions($setting) as $option) {
            $label = "{$option->asset} - {$option->network}";

            if ($clean === $label || $text === "💲 {$label}") {
                return $option;
            }
        }

        return null;
    }

    private function createUserBotCryptoOrder(
        UserBotTelegram $bot,
        UserBotSetting $setting,
        UserBotSession $session,
        string|int $chatId,
        bool $isVolumePartner,
        bool $isBothPartner,
        bool $isVolumeAccount
    ): void {
        $stateData = $session->state_data ?: [];
        $selected = $stateData['selected_plan'] ?? null;
        $amount = (int) ($stateData['amount'] ?? 0);
        $trafficGb = $stateData['traffic_gb'] ?? null;
        $orderType = $stateData['order_type'] ?? 'buy_account';

        if (
            $orderType === 'buy_traffic'
            && $this->blockExpiredTimeAccountTrafficPurchase($bot, $setting, $session, $chatId)
        ) {
            return;
        }

        $session->refresh();
        $isVolumeAccount = $session->is_logged_in
            ? $this->isLoggedInVolumeAccount($session)
            : ($isVolumePartner && !$isBothPartner);

        if (!$selected || $amount <= 0) {
            $session->update(['state' => null, 'state_data' => null]);
            $bot->sendMessage($chatId, "⚠️ اطلاعات سفارش ناقص است. لطفاً دوباره شروع کنید", UserBotKeyboard::back());
            return;
        }

        $asset = (string) ($stateData['crypto_asset'] ?? '');
        $network = (string) ($stateData['crypto_network'] ?? '');

        $wallet = CryptoPaymentOption::query()
            ->where('context', 'user_bot')
            ->where('owner_type', $setting->owner_type)
            ->where('owner_id', $setting->owner_id)
            ->where('asset', $asset)
            ->where('network', $network)
            ->where('enabled', true)
            ->first();

        if (!$wallet || trim((string) $wallet->wallet_address) === '') {
            $bot->sendMessage($chatId, "⛔ این ارز دیجیتال فعال نیست یا آدرس ولت آن تنظیم نشده است", UserBotKeyboard::back());
            return;
        }

        UserBotOrder::where('setting_id', $setting->id)
            ->where('session_id', $session->id)
            ->whereIn('status', ['crypto_pending', 'crypto_checking'])
            ->whereNotNull('crypto_expires_at')
            ->where('crypto_expires_at', '<=', now())
            ->update(['status' => 'expired']);

        $activeOrder = UserBotOrder::where('setting_id', $setting->id)
            ->where('session_id', $session->id)
            ->whereIn('status', ['crypto_pending', 'crypto_checking'])
            ->where('crypto_expires_at', '>', now())
            ->latest('id')
            ->first();

        if ($activeOrder && ($activeOrder->order_type !== $orderType || $activeOrder->plan_key !== $selected['plan_key']
            || $activeOrder->account_email !== (in_array($orderType,['buy_account','store'],true) ? null : $session->account_email)
            || (string) $activeOrder->requested_email !== strtolower($stateData['requested_email'] ?? '')
            || (int) $activeOrder->traffic_gb !== (int) $trafficGb || (int) $activeOrder->amount !== (int) $amount)) {
            $bot->sendMessage($chatId, '⚠️ ابتدا سفارش رمزارزی قبلی را پرداخت یا لغو کنید.', UserBotKeyboard::back());
            return;
        }
        if ($activeOrder) {
            $session->update([
                'state' => null,
                'state_data' => null,
            ]);

            $session = $session->fresh();

            $this->sendUserBotCryptoOrderMessage($bot, $setting, $session, $activeOrder, true, $isVolumePartner, $isBothPartner, $isVolumeAccount);
            return;
        }

        try {
            $rateToman = app(CryptoRateService::class)->tomanRate($wallet->asset);
        } catch (\Throwable $e) {
            $bot->sendMessage($chatId, "⛔ دریافت نرخ ارز ممکن نیست. چند دقیقه بعد دوباره تلاش کنید.", UserBotKeyboard::back());
            return;
        }

        if ($rateToman <= 0) {
            $bot->sendMessage($chatId, "⛔ نرخ ارز معتبر نیست", UserBotKeyboard::back());
            return;
        }

        $baseCryptoAmount = round($amount / $rateToman, 6);
        $uniqueExtra = random_int(11, 999) / 1000000;
        $cryptoAmount = round($baseCryptoAmount + $uniqueExtra, 6);

        $bscStartBlock = null;

        if (strtoupper((string) $wallet->network) === 'BEP20') {
            $bscStartBlock = $this->resolveUserBotBscStartBlock($setting);
        }

        try {
            $order = DB::transaction(function () use (
                $setting, $session, $stateData, $orderType, $selected, $trafficGb, $amount, $wallet,
                $cryptoAmount, $baseCryptoAmount, $uniqueExtra, $bscStartBlock, $chatId, $rateToman
            ) {
                UserBotSetting::query()->whereKey($setting->id)->lockForUpdate()->firstOrFail();
                $existing = UserBotOrder::query()->where('setting_id', $setting->id)->where('session_id', $session->id)
                    ->whereIn('status', ['crypto_pending', 'crypto_checking'])->where('crypto_expires_at', '>', now())
                    ->latest('id')->first();
                if ($existing) {
                    return $existing;
                }
                $offer = app(UserBotOffers::class)->confirm($setting, $session, $stateData, [
                    'selected_plan' => $selected,
                    'telegram_chat_id' => $chatId,
                    'telegram_username' => $session->telegram_username,
                ]);
                return UserBotOrder::create($offer + [
                    'setting_id' => $setting->id,
                    'session_id' => $session->id,
                    'order_type' => $orderType,
                    'order_code' => $this->generateOrderCode(),
                    'plan_key' => $selected['plan_key'] ?? null,
                    ...isset($stateData['requested_email']) ? ['requested_email' => $stateData['requested_email']] : [],
                    'account_email' => $orderType==='store' ? null : $session->account_email,
                    'traffic_gb' => $trafficGb ? (int) $trafficGb : null,
                    'amount' => $amount,
                    'payment_method' => 'crypto',
                    'crypto_asset' => $wallet->asset,
                    'crypto_network' => $wallet->network,
                    'crypto_wallet_address' => $wallet->wallet_address,
                    'crypto_amount' => $cryptoAmount,
                    'crypto_base_amount' => $baseCryptoAmount,
                    'crypto_unique_extra' => $uniqueExtra,
                    'crypto_expires_at' => now()->addMinutes(30),
                    'bsc_start_block' => $bscStartBlock,
                    'bsc_last_checked_block' => null,
                    'crypto_meta' => [
                        'telegram_chat_id' => $chatId,
                        'telegram_username' => $session->telegram_username,
                        'rate_toman' => $rateToman,
                        'rate_source' => 'nobitex',
                    ],
                    'status' => 'crypto_pending',
                ]);
            }, 3);
        } catch (UserBotOfferChanged) {
            $this->refreshOfferQuote($bot, $setting, $session, $chatId);
            return;
        } catch (\DomainException $e) {
            $bot->sendMessage($chatId, '⚠️ '.e($e->getMessage()), UserBotKeyboard::back());
            return;
        }

        $session->update([
            'state' => null,
            'state_data' => null,
        ]);

        $this->sendUserBotCryptoOrderMessage($bot, $setting, $session, $order, !$order->wasRecentlyCreated, $isVolumePartner, $isBothPartner, $isVolumeAccount);
    }

    private function sendUserBotCryptoOrderMessage(
        UserBotTelegram $bot,
        UserBotSetting $setting,
        UserBotSession $session,
        UserBotOrder $order,
        bool $existing,
        bool $isVolumePartner,
        bool $isBothPartner,
        bool $isVolumeAccount
    ): void {
        $remainingText = 'نامشخص';

        if ($order->crypto_expires_at) {
            $seconds = (int) now()->diffInSeconds($order->crypto_expires_at, false);

            if ($seconds <= 0) {
                $remainingText = 'منقضی شده';
            } else {
                $minutes = intdiv($seconds, 60);
                $remainSeconds = $seconds % 60;
                $remainingText = number_format($minutes, 0, '.', ',') . " دقیقه و " . number_format($remainSeconds, 0, '.', ',') . " ثانیه";

                $remainingText = str_replace(
                    ['0','1','2','3','4','5','6','7','8','9'],
                    ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'],
                    $remainingText
                );
            }
        }

        if ($order->status === 'crypto_checking') {
            $orderNo = $order->order_code ?: $order->id;

            $msg =
                "⏳ سفارش رمزارزی قبلی شما در حال بررسی است\n\n"
                . "تا دریافت نتیجه، امکان ثبت سفارش رمزارزی جدید وجود ندارد.\n\n"
                . "شماره سفارش: <b>{$orderNo}</b>\n\n"
                . "مبلغ سفارش: " . number_format((int) $order->amount) . " تومان\n"
                . "ارز: <code>".e($order->crypto_asset)."</code>\n"
                . "شبکه: <code>".e($order->crypto_network)."</code>\n"
                . "مبلغ دقیق پرداخت: <code>" . number_format((float) $order->crypto_amount, 6, '.', '') . "</code>\n"
                . "زمان باقی‌مانده تا انقضای سفارش: {$remainingText}";

            $bot->sendMessage(
                $session->telegram_chat_id,
                $msg,
                $session->is_logged_in
                    ? UserBotKeyboard::forSession($session, $setting)
                    : (new BotAccounts($setting,$session))->guestHome($isVolumePartner && !$isBothPartner)
            );

            return;
        }

        $orderNo = $order->order_code ?: $order->id;
        $payload = $order->payload ?: [];
        $selected = $payload['selected_plan'] ?? [];

        $msg =
            ($existing ? "⚠️ شما یک سفارش رمزارزی فعال دارید:\n\n" : "💲 سفارش پرداخت رمزارزی ایجاد شد:\n\n")
                        . $this->buildUserBotOrderSummaryText(
                $session,
                (string) $order->order_type,
                is_array($selected) ? $selected : [],
                $order->traffic_gb ? (int) $order->traffic_gb : null,
                (int) $order->amount,
                '💰 مبلغ قابل پرداخت', $order
            )
            . "\n\n"
            . "شماره سفارش: <b>{$orderNo}</b>\n"
            . "وضعیت: در انتظار پرداخت\n"
            . "\n\n━━━━━━━━━━━━━━━\n\n"
            . "ارز: <code>".e($order->crypto_asset)."</code>\n"
            . "شبکه: <code>".e($order->crypto_network)."</code>\n"
            . "مبلغ دقیق پرداخت: <code>" . number_format((float) $order->crypto_amount, 6, '.', '') . "</code>\n\n"
            . "آدرس ولت:\n\n<code>".e($order->crypto_wallet_address)."</code>\n\n"
            . "⏳ مهلت پرداخت: ۳۰ دقیقه\n"
            . ($order->offer_id ? "سهمیهٔ این سفارش تا پایان مهلت پرداخت رزرو است.\n" : '')
            . "⏱ زمان باقی‌مانده تا انقضای سفارش: {$remainingText}\n"
            . "\n\n━━━━━━━━━━━━━━━\n\n"
            . "📌 حتماً نام ارز - شبکه انتقال - مبلغ دقیق - آدرس ولت را مطابق موارد بالا رعایت کنید.\n"
            . "بعد از پرداخت، سیستم به‌صورت خودکار تراکنش را بررسی می‌کند و سفارش شما انجام خواهد شد.";

        if ($order->status === 'crypto_pending') {
            $bot->sendMessage(
                $session->telegram_chat_id,
                $msg . "\n\n🔴 بعد از انجام انتقال، دکمه زیر را بزنید:",
                UserBotKeyboard::cryptoOrderActions($order->id)
            );

            return;
        }

        $bot->sendMessage(
            $session->telegram_chat_id,
            $msg,
            $session->is_logged_in
                ? UserBotKeyboard::forSession($session, $setting)
                : (new BotAccounts($setting,$session))->guestHome($isVolumePartner && !$isBothPartner)
        );
    }

    private function resolveUserBotBscStartBlock(UserBotSetting $setting): ?int
    {
        $apiKey = trim((string) ($setting->crypto_bscscan_api_key ?? ''));

        if ($apiKey === '') {
            return null;
        }

        try {
            $res = Http::timeout(15)->post('https://bsc-mainnet.nodereal.io/v1/' . $apiKey, [
                'jsonrpc' => '2.0',
                'method' => 'eth_blockNumber',
                'params' => [],
                'id' => 1,
            ]);

            $latestHex = $res->json('result');

            if (!is_string($latestHex) || !str_starts_with($latestHex, '0x')) {
                return null;
            }

            $latest = hexdec($latestHex);
            $latestSafe = max(0, $latest - 3);

            return max(0, $latestSafe - 300);
        } catch (\Throwable $e) {
            return null;
        }
    }

}

