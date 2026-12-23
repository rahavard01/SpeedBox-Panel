<?php

namespace App\Services\Growth;

use App\Models\UserBotSetting;
use App\Services\BotAccountMessages as Message;
use App\Services\UserBot\UserBotKeyboard;
use App\Services\UserBot\UserBotTelegram;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ContestNotices
{
    public const TABLE = 'growth_contest_participants';

    private const TITLE = "🏆 <b>معرفی به دوستان</b>\n\n";

    private const FINAL = "🏆 <b>نتایج مسابقه معرفی به دوستان</b>\n\n";

    private const MEDALS = [1 => '🥇', 2 => '🥈', 3 => '🥉'];

    private const NAMES = [1 => 'اول', 2 => 'دوم', 3 => 'سوم'];

    public static function person(int $id, int $sender)
    {
        return DB::table(self::TABLE)->where(['campaign_id' => $id, 'sender' => $sender]);
    }

    // All writers lock the campaign first. Only the first credit starts the minute.
    public static function credited(object $campaign, int $sender): void
    {
        if ($campaign->ends <= time()) {
            return;
        }
        $due = time() + 60;
        self::person($campaign->id, $sender)->update([
            'pending' => DB::raw('pending + 1'),
            'progress_due' => DB::raw("COALESCE(progress_due, $due)"),
        ]);
    }

    public static function standings(object $campaign)
    {
        return DB::table('growth_contest_entries')->where('campaign_id', $campaign->id)
            ->selectRaw('sender, count(verified_at) as score, row_number() over (order by count(verified_at) desc, max(verified_at), sender) as position')
            ->groupBy('sender');
    }

    public static function snapshot(object $campaign): void
    {
        $min = Campaigns::rules($campaign)['threshold'];
        $due = time();
        // Ranked inserts in bounded batches, including entrants with zero credits.
        DB::query()->fromSub(self::standings($campaign), 'ranked')->chunkById(400, function ($rows) use ($campaign, $min, $due) {
            $records = [];
            foreach ($rows as $row) {
                $records[] = ['campaign_id' => $campaign->id, 'sender' => $row->sender, 'score' => $row->score,
                    'position' => $row->score >= $min ? $row->position : null,
                    'pending' => 0, 'end_due' => null, 'progress_due' => null, 'result_due' => $due];
            }
            DB::table(self::TABLE)->upsert($records, ['campaign_id', 'sender'], ['score', 'position', 'pending', 'end_due', 'progress_due', 'result_due']);
        }, 'sender');
    }

    public static function delivered(int $id, int $sender): void
    {
        self::person($id, $sender)->whereNull('result_due')->update(['delivery_due' => time()]);
    }

    public static function run(): void
    {
        $deadline = microtime(true) + 40;
        foreach (['result', 'delivery', 'end', 'progress'] as $type) {
            $field = $type.'_due';
            $batch = DB::table(self::TABLE)->where($field, '<=', time())->orderBy($field)->orderBy('id')->limit(60)->get();
            foreach ($batch as $job) {
                if (microtime(true) > $deadline) {
                    return;
                }
                $claim = DB::transaction(function () use ($job, $field, $type) {
                    $c = DB::table('growth_campaigns')->lockForUpdate()->find($job->campaign_id);
                    $query = DB::table(self::TABLE)->where('id', $job->id);
                    $p = (clone $query)->where($field, '<=', time())->lockForUpdate()->first();
                    if (! $p || ! $c) {
                        return;
                    }
                    if ($type === 'progress' && time() >= $c->ends) {
                        $query->update(['progress_due' => null, 'pending' => 0]);

                        return;
                    }
                    $bot = UserBotSetting::where('owner_id', $c->owner_id)->where('is_enabled', true)->find($c->setting_id);
                    $prize = DB::table('growth_contest_prizes')->where(['campaign_id' => $c->id, 'sender' => $p->sender]);
                    $winner = in_array($type, ['result', 'delivery']) ? (clone $prize)->first() : null;
                    if (! $bot || ! $bot->bot_token || ($winner && $type === 'result' && ! $winner->delivered_at && blank($bot->support_username))) {
                        $query->update([$field => time() + 300]);

                        return;
                    }
                    // Freeze the count and the aggregated delta under the same campaign lock.
                    $payload = self::message($type, $c, $p, $winner, $bot);
                    $updates = [$field => null, 'last_notice' => $type.':sending'];
                    if ($type === 'progress') {
                        $updates['pending'] = 0;
                    }
                    if ($type === 'end') {
                        $updates['progress_due'] = null;
                    }
                    if ($winner && $type === 'result') {
                        $prize->update(['notice' => 'sending']);
                    }
                    $query->update($updates);

                    return [$bot, $p, $winner, $payload];
                }, 3);
                if (! $claim) {
                    continue;
                }
                [$bot,$p,$winner,[$text,$keys]] = $claim;
                // Never hold database locks across Telegram requests or replay ambiguous timeouts.
                try {
                    (new UserBotTelegram($bot->bot_token))->sendMessage($p->sender, $text, $keys);
                    $state = 'sent';
                } catch (\Throwable $e) {
                    $state = 'unconfirmed';
                    Log::warning('growth.contest_notice', ['participant' => $p->id, 'event' => $type, 'error' => get_class($e)]);
                }
                DB::table(self::TABLE)->where('id', $p->id)->where('last_notice', $type.':sending')->update(['last_notice' => $type.':'.$state]);
                if ($winner && $type === 'result') {
                    DB::table('growth_contest_prizes')->where('id', $winner->id)->update(['notice' => $state]);
                }
            }
        }
    }

    private static function message(string $type, object $c, object $p, ?object $winner, UserBotSetting $bot): array
    {
        $min = Campaigns::rules($c)['threshold'];
        if ($type === 'end' || $type === 'progress') {
            [$n,$rank] = ContestBot::stats($c, $p->sender, $type === 'progress');
            $score = Message::display($n);
            if ($type === 'end') {
                return [self::TITLE."🏁 مسابقه به پایان رسید.\n\n✅ دعوت‌های موفق شما: <b>$score</b>\n\nنتایج پس از بررسی و تأیید برگزارکننده اعلام خواهد شد.", null];
            }
            $rankLine = $rank ? "\n📊 رتبه فعلی شما: <b>".Message::display($rank).'</b>' : '';
            if ($n >= $min && $n - $p->pending < $min) {
                return ["🎉 <b>تبریک!</b>\n\nبه حداقل دعوت لازم برای شرکت در مسابقه رسیدید.\n\n✅ دعوت‌های موفق: <b>$score</b>".$rankLine, null];
            }
            $delta = $p->pending === 1 ? 'یک' : Message::display($p->pending);

            return [self::TITLE."✅ $delta دعوت موفق برای شما ثبت شد.\n\n👥 دعوت‌های موفق: <b>$score</b>".$rankLine, null];
        }
        $score = Message::display($p->score);
        $rank = Message::display($p->position ?? 0);
        $limit = Message::display($min);
        $keys = [];
        if ($winner) {
            $place = $winner->place;
            $line = self::MEDALS[$place]." رتبه نهایی: <b>$rank</b>";
            $amount = '💰 مبلغ جایزه: <b>'.Message::money($winner->amount).'</b>';
            if ($type === 'delivery') {
                return [self::TITLE."✅ تحویل جایزه شما توسط برگزارکننده ثبت شد.\n\n$line\n$amount\n\nاز همراهی شما سپاسگزاریم.", null];
            }
            $text = '🎉 تبریک! شما برنده جایزه نفر '.self::NAMES[$place]." مسابقه شدید.\n\n$line\n✅ دعوت‌های موفق: <b>$score</b>\n$amount";
            if ($winner->delivered_at) {
                $text .= "\n\n✅ تحویل جایزه شما توسط برگزارکننده ثبت شد.";
            } else {
                $text .= "\n\nبرای دریافت جایزه با پشتیبانی در ارتباط باشید.";
                $keys = UserBotKeyboard::support($bot->support_username)['inline_keyboard'];
            }
        } elseif (! DB::table('growth_contest_prizes')->where('campaign_id', $c->id)->exists()) {
            return [self::FINAL."این مسابقه بدون برنده به پایان رسید.\n\n✅ دعوت‌های موفق شما: <b>$score</b>\n👥 حداقل دعوت موردنیاز: <b>$limit</b>", null];
        } elseif ($p->position) {
            $text = "✅ دعوت‌های موفق: <b>$score</b>\n📊 رتبه نهایی شما: <b>$rank</b>\n\nاز همراهی شما در این مسابقه سپاسگزاریم. امیدواریم در مسابقات آینده از برندگان باشید.";
        } else {
            $text = "✅ دعوت‌های موفق: <b>$score</b>\n👥 حداقل دعوت موردنیاز: <b>$limit</b>\n\nتعداد دعوت‌های موفق شما به حد نصاب لازم برای رتبه‌بندی نرسید.\n\nاز همراهی شما در این مسابقه سپاسگزاریم.";
        }
        $keys[] = [['text' => '📊 مشاهده نتایج مسابقه', 'callback_data' => 'contest:results:'.$c->id]];

        return [self::FINAL.$text, ['inline_keyboard' => $keys]];
    }

    public static function results(object $c, int $sender): ?string
    {
        $p = self::person($c->id, $sender)->first();
        if (! $p || ! isset(Campaigns::rules($c)['finalized_at'])) {
            return null;
        }
        $text = self::FINAL.'📅 پایان مسابقه: '.Message::date($c->ends)."\n📌 معیار دعوت موفق: ".ContestBot::criterion($c);
        $mine = '';
        foreach (FriendContest::leaders($c) as $prize) {
            $place = $prize->place;
            $amount = Message::money($prize->amount);
            $text .= "\n\n".self::MEDALS[$place].' <b>نفر '.self::NAMES[$place]."</b>\nدعوت‌های موفق: ".Message::display($prize->score)."\nمبلغ جایزه: ".$amount;
            if ($prize->sender == $sender) {
                $mine = "\nمبلغ جایزه: $amount\nوضعیت جایزه: ".($prize->delivered_at ? '✅ تحویل شده' : '⏳ در انتظار تحویل');
            }
        }

        return $text."\n\n👤 <b>عملکرد شما</b>\nدعوت‌های موفق: ".Message::display($p->score)
            .($p->position ? "\nرتبه نهایی: ".Message::display($p->position) : "\nبه حد نصاب نرسیدید.").$mine;
    }
}
