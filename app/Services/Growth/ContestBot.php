<?php

namespace App\Services\Growth;

use App\Models\UserBotSession;
use App\Models\UserBotSetting;
use App\Services\BotAccountMessages as Message;
use App\Services\UserBot\BotAccounts;
use App\Services\UserBot\UserBotKeyboard;
use App\Services\UserBot\UserBotTelegram;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class ContestBot
{
    public const MENU = '🏆 '.FriendContest::TITLE;

    public const SHARE = '📤 دعوت از دوستان';
    public const TERMS = '📜 شرایط رویداد';

    private static function current(UserBotSetting $bot, UserBotSession $session)
    {
        if (! $session->is_logged_in || $session->telegram_chat_id == $bot->owner_telegram_chat_id) {
            return null;
        }
        if ($live = FriendContest::live($bot)) {
            return $live;
        }
        if (! Schema::hasTable(ContestNotices::TABLE)) {
            return null;
        }

        return Campaigns::owned($bot)->where('rules->kind', 'contest')
            ->where(fn ($q) => $q->whereNull('rules->mode')->orWhere('rules->mode','competition'))
            ->whereNull('rules->removed_at')->whereNull('rules->finalized_at')
            ->where('starts', '<=', time())->whereIn('id', DB::table(ContestNotices::TABLE)
            ->where('sender', $session->telegram_user_id)->select('campaign_id'))
            ->latest('ends')->first();
    }

    public static function rows(UserBotSetting $bot, UserBotSession $session): array
    {
        return self::current($bot, $session) ? [[self::MENU]] : [];
    }

    public static function criterion(object $c): string
    {
        return Campaigns::rules($c)['criterion'] === 'join' ? 'تأیید عضویت در کانال' : 'اولین خرید موفق';
    }

    public static function stats(object $c, int $sender, bool $includeRank = true): array
    {
        $score = DB::table('growth_contest_entries')->where(['campaign_id' => $c->id, 'sender' => $sender])->whereNotNull('verified_at')->count();
        $rank = $includeRank && $score >= Campaigns::rules($c)['threshold'] ? DB::query()->fromSub(ContestNotices::standings($c), 'scores')
            ->where('sender', $sender)->value('position') : null;

        return [$score, $rank];
    }

    private static function terms(object $c): string
    {
        $r = Campaigns::rules($c);
        $steps = ['دوستانتان باید برای اولین بار از طریق لینک اختصاصی شما وارد ربات شوند.'];
        if ($r['criterion'] === 'join') {
            $steps[] = 'هر دوست باید عضو کانال شود و عضویت خود را در ربات تأیید کند.';
            $steps[] = 'کاربرانی که از قبل عضو کانال بوده‌اند، دعوت موفق محسوب نمی‌شوند.';
        } else {
            $steps[] = 'هر دوست باید تا پایان مسابقه اولین خرید موفق اکانت خود را انجام دهد.';
        }
        $steps[] = 'هر کاربر فقط یک بار محاسبه می‌شود.';
        $steps[] = 'برای قرار گرفتن در رتبه‌بندی، حداقل '.Message::display($r['threshold']).' دعوت موفق لازم است.';
        $steps[] = 'در صورت برابری تعداد دعوت‌های موفق، اولویت با کاربری است که زودتر به این تعداد رسیده باشد.';
        $steps[] = 'نتایج پس از پایان مسابقه و تأیید برگزارکننده اعلام می‌شود.';

        return "📜 <b>شرایط مسابقه</b>\n\n▪️ ".implode("\n\n▪️ ", $steps);
    }

    private static function rewardMenu(UserBotTelegram $api, UserBotSetting $bot, UserBotSession $session, object $c, string $action): void
    {
        $chat = (int) $session->telegram_chat_id;
        $r = ReferralRewards::issue($bot, $session, $c);
        if (!$r) {
            $api->sendMessage($chat, 'برای دریافت پاداش، به یک اکانت فعال خریداری‌شده از همین ربات نیاز دارید که در این رویداد استفاده نشده باشد.');
            return;
        }
        $keyboard = $session->state === 'buy_waiting_receipt' ? null :
            UserBotKeyboard::reply([[self::SHARE], [self::TERMS], [BotAccounts::BACK]]);
        $join = $r['criterion'] === 'join';
        if ($action === 'conditions' || $action === 'terms') {
            $terms = ['دوست شما باید برای اولین بار با لینک اختصاصی شما وارد این ربات شود.',
                $join ? 'دوست شما نباید از قبل عضو کانال باشد. پس از عضویت باید تا پایان رویداد آن را در ربات تأیید کند.' :
                    'دوست شما باید تا پایان رویداد اولین خرید موفق اکانت خود را در همین ربات انجام دهد.',
                'هر نفر یک بار محاسبه می‌شود. دعوت از خود و دعوت متقابل پذیرفته نمی‌شود.'];
            if ($join) $terms[] = 'عضویت پس از ۲۴ ساعت دوباره بررسی می‌شود، حتی اگر رویداد تمام شده باشد. خروج و عضویت مجدد پاداش دیگری ندارد.';
            $terms[] = 'پاداش هر دعوت موفق به اکانت واجد شرایط شما اضافه می‌شود. اگر چند اکانت واجد شرایط داشته باشید، خودتان انتخاب می‌کنید.';
            $api->sendMessage($chat, "📜 <b>شرایط رویداد</b>\n\n▪️ ".implode("\n\n▪️ ", $terms), $keyboard);
            return;
        }
        if ($action === 'share') {
            $url = 'https://t.me/'.$bot->bot_username.'?start='.FriendContest::token($c, $chat);
            $api->sendMessage($chat, "👋 از طریق لینک زیر به ربات بپیوند و سرویس‌ها رو ببین 👇\n\n".e($url), $keyboard);
            return;
        }
        $invites = DB::table('growth_contest_entries')->where(['campaign_id'=>$c->id, 'sender'=>$chat]);
        $score = (clone $invites)->whereNotNull('verified_at')->count();
        $pending = $join ? "\n⏳ در انتظار تأیید: ".Message::display($invites->whereNotNull('reward_due')->count()) : '';
        $unit = $r['service']==='smartdns' ? ' روز' : ' گیگابایت';
        $service = Message::serviceRow(\App\Services\SubscriptionServiceType::label($r['service']));
        $paid = Gifts::history($session)->where(['campaign_id'=>$c->id, 'state'=>'claimed'])->count();
        $api->sendMessage($chat, "👥 <b>معرفی به دوستان</b>\n\n🎁 پاداش هر دعوت موفق: ".Message::display($r['reward']).$unit
            ."\n".$service."\n📌 معیار دعوت موفق: ".self::criterion($c).($join ? "\n⏳ بررسی مجدد عضویت پس از ۲۴ ساعت" : '')
            ."\n\n✅ دعوت‌های موفق: ".Message::display($score).$pending
            ."\n🎁 پاداش‌های دریافت‌شده: ".Message::display($paid*$r['reward']).$unit
            ."\n\n📅 پایان رویداد: ".Message::date($c->ends), $keyboard);
    }

    public static function show(UserBotTelegram $api, UserBotSetting $bot, UserBotSession $session, string $action = 'menu', int $id = 0): void
    {
        $chat = $session->telegram_chat_id;
        $sender = (int) $session->telegram_user_id;
        $back = ['inline_keyboard' => [[['text' => BotAccounts::BACK, 'callback_data' => 'gift:home']]]];
        $unavailable = 'در حال حاضر رویدادی در دسترس نیست';
        if ($chat == $bot->owner_telegram_chat_id || $sender != $chat) {
            $api->sendMessage($chat, $unavailable, $back);

            return;
        }
        // A personal result belongs to this Telegram user and bot, even after archival.
        if ($action === 'results') {
            $c = Campaigns::owned($bot)->where('rules->kind', 'contest')->find($id);
            $api->sendMessage($chat, ($c ? ContestNotices::results($c, $sender) : null) ?? $unavailable);

            return;
        }
        $accounts = new BotAccounts($bot, $session);
        $entries = $session->is_logged_in ? $accounts->entries() : collect();
        if ($entries->isEmpty()) {
            $api->sendMessage($chat, '🔐 برای معرفی به دوستان، ابتدا وارد اکانت خود شوید.',
                $session->state === 'buy_waiting_receipt' ? null : UserBotKeyboard::reply([['🔐 ورود'], [BotAccounts::BACK]]));

            return;
        }
        $c = self::current($bot, $session);
        if (! $c || ($id && $id != $c->id)) {
            $api->sendMessage($chat, $unavailable, $back);

            return;
        }
        $r = Campaigns::rules($c);
        if (ReferralRewards::enabled($r)) {
            self::rewardMenu($api, $bot, $session, $c, $action);
            return;
        }
        $date = Message::date($c->ends);
        $criterion = self::criterion($c);
        [$n,$rank] = self::stats($c, $sender);
        $score = Message::display($n);
        $stats = "✅ دعوت‌های موفق: <b>$score</b>".($rank ? "\n📊 رتبه فعلی شما: <b>".Message::display($rank).'</b>' : '');
        $title = "🏆 <b>معرفی به دوستان</b>\n\n";
        $details = "📅 پایان مسابقه: $date\n📌 معیار دعوت موفق: $criterion";
        if ($c->ends <= time()) {
            $api->sendMessage($chat, $title."⏳ وضعیت مسابقه: در انتظار تأیید نتایج\n\n$details\n\n✅ دعوت‌های موفق شما: <b>$score</b>\n\nنتیجه نهایی پس از تأیید برگزارکننده برای شما ارسال می‌شود.", $back);

            return;
        }
        if (! $c->active || FriendContest::live($bot)?->id != $c->id) {
            $api->sendMessage($chat, $title."⏸ وضعیت مسابقه: متوقف شده\n\n$details\n\n$stats\n\nمسابقه به‌صورت موقت متوقف شده است. دعوت‌های موفق قبلی شما محفوظ هستند.", $back);

            return;
        }
        if ($action === 'terms') {
            $back['inline_keyboard'][0][0]['callback_data'] = 'contest:menu:'.$c->id;
            $api->sendMessage($chat, self::terms($c), $back);

            return;
        }
        if (! FriendContest::rememberLink($c, $sender, $entries)) {
            $api->sendMessage($chat, 'این اکانت قبلاً در این مسابقه شرکت کرده است.', $back);

            return;
        }
        $url = 'https://t.me/'.$bot->bot_username.'?start='.FriendContest::token($c, $sender);
        $lines = [$title.$details, '👥 حداقل دعوت برای شرکت در مسابقه: '.Message::display($r['threshold']), '',
            '🥇 نفر اول: '.Message::money($r['prizes'][0]), '🥈 نفر دوم: '.Message::money($r['prizes'][1]),
            '🥉 نفر سوم: '.Message::money($r['prizes'][2]), '', $stats, '', '🔗 لینک اختصاصی شما', e($url)];
        $api->sendMessage($chat, implode("\n", $lines), ['inline_keyboard' => [
            [['text' => '📤 دعوت از دوستان', 'url' => 'https://t.me/share/url?url='.rawurlencode($url)]],
            [['text' => '📜 شرایط مسابقه', 'callback_data' => 'contest:terms:'.$c->id]],
            $back['inline_keyboard'][0],
        ]]);
    }

    public static function notices(): void
    {
        if (! Schema::hasTable('growth_contest_prizes')) {
            return;
        }
        $ready = Schema::hasTable(ContestNotices::TABLE);
        if ($ready) {
            ContestNotices::run();
        }
        // Only old winners awaiting notification before the upgrade use this path.
        $queue = DB::table('growth_contest_prizes as p')->join('growth_campaigns as c', 'p.campaign_id', '=', 'c.id')
            ->when($ready, fn ($q) => $q->whereNotExists(fn ($sub) => $sub->selectRaw('1')->from(ContestNotices::TABLE.' as a')
                ->whereColumn('a.campaign_id', 'p.campaign_id')->whereColumn('a.sender', 'p.sender')))
            ->where('p.notice', 'queued')->orderBy('p.id')->limit(10)
            ->get(['p.*', 'c.setting_id', 'c.owner_id']);
        foreach ($queue as $winner) {
            $prize = DB::table('growth_contest_prizes')->where('id', $winner->id);
            // Claim before contacting Telegram. An ambiguous timeout must not trigger a duplicate message.
            if (! (clone $prize)->where('notice', 'queued')->update(['notice' => 'sending'])) {
                continue;
            }
            try {
                $bot = UserBotSetting::where('owner_id', $winner->owner_id)->where('is_enabled', true)->findOrFail($winner->setting_id);
                if (blank($bot->support_username)) {
                    throw new \RuntimeException('Missing support contact');
                }
                $text = "🏆 <b>معرفی به دوستان</b>\n\nشما با ".Message::display($winner->score).' دعوت موفق، رتبه '
                    .Message::display($winner->place)." مسابقه را کسب کردید\nمبلغ جایزه: ".Message::money($winner->amount)
                    .($winner->delivered_at ? '' : "\n\nبرای دریافت جایزه به پشتیبانی پیام دهید");
                (new UserBotTelegram($bot->bot_token))->sendMessage($winner->sender, $text, UserBotKeyboard::support($bot->support_username));
                $prize->update(['notice' => 'sent']);
            } catch (\Throwable $e) {
                $prize->update(['notice' => 'unconfirmed']);
                Log::warning('growth.contest_notice', ['prize' => $winner->id, 'type' => $e::class]);
            }
        }
    }
}
