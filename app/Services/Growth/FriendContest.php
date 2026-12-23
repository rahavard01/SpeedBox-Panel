<?php

namespace App\Services\Growth;

use App\Models\UserBotSession;
use App\Models\UserBotSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FriendContest
{
    public const TITLE = 'معرفی به دوستان';

    public static function isContest(array $rules): bool
    {
        return ($rules['kind'] ?? null) === 'contest';
    }

    public static function channel(UserBotSetting $bot): ?string
    {
        return $bot->force_channel_join_enabled && filled($bot->force_channel_join_chat)
            ? strtolower(trim($bot->force_channel_join_chat)) : null;
    }

    public static function live(UserBotSetting $bot)
    {
        if (! Campaigns::available($bot) || ! Schema::hasTable('growth_contest_entries')) {
            return null;
        }

        $campaign = Campaigns::owned($bot)->where('rules->kind', 'contest')
            ->where('active', true)->where('starts', '<=', time())->where('ends', '>', time())->first();
        if (! $campaign) {
            return null;
        }

        $rules = Campaigns::rules($campaign);

        return $rules['criterion'] === 'purchase' || (self::channel($bot) && self::channel($bot) === $rules['channel'])
            ? $campaign : null;
    }

    public static function guardSettings(UserBotSetting $bot, array $data): void
    {
        if (! Schema::hasTable('growth_campaigns')) {
            return;
        }
        $open = Campaigns::owned($bot)->where('ends', '>', time())->whereNull('rules->removed_at');
        if (! $bot->active_users_only && ! empty($data['active_users_only'])) {
            abort_if((clone $open)->where('active', true)->where(fn($q)=>$q->whereNull('rules->kind')->orWhere('rules->kind','!=','wheel'))->whereNull('rules->budget')->exists(), 422,
                'برای فعال‌سازی ورود اجباری کاربران، ابتدا رویدادهای جذب کاربران جدید را متوقف کنید.');
        }
        $enabled = (bool) ($data['force_channel_join_enabled'] ?? $bot->force_channel_join_enabled);
        $channel = strtolower(trim((string) (array_key_exists('force_channel_join_chat', $data) ? $data['force_channel_join_chat'] : $bot->force_channel_join_chat)));
        if (! self::channel($bot) || ($enabled && $channel === self::channel($bot)) || ! Schema::hasTable('growth_contest_entries')) {
            return;
        }
        abort_if(Campaigns::owned($bot)->where('rules->mode','reward')->where('rules->criterion','join')
            ->whereIn('id', DB::table('growth_contest_entries')->whereNotNull('joined_at')->whereNotNull('reward_due')->select('campaign_id'))->exists(),
            422, 'تا پایان بررسی عضویت دعوت‌شدگان امکان تغییر یا غیرفعال کردن کانال وجود ندارد.');
        $locked = $open->where('rules->kind', 'contest')->where('rules->criterion', 'join')
            ->where(fn ($q) => $q->where('active', true)->orWhereIn('id', DB::table('growth_contest_entries')->select('campaign_id')))->exists();
        abort_if($locked, 422, $enabled ? 'تا پایان رویداد معرفی به دوستان، امکان تغییر کانال عضویت اجباری وجود ندارد.' :
            'به دلیل وجود رویداد معرفی به دوستان با معیار عضویت در کانال، امکان غیرفعال کردن عضویت اجباری تا پایان رویداد وجود ندارد.');
    }

    public static function availableAccount(int $id, $entries): ?int
    {
        $accounts = $entries->pluck('link.user_id');
        $used = DB::table(ContestNotices::TABLE)->where('campaign_id', $id)
            ->whereIn('account_id', $accounts)->pluck('account_id');

        return $accounts->diff($used)->first();
    }

    // Issuance survives logout, but only an actual referral creates a participant.
    public static function rememberLink(object $campaign, int $sender, $entries): bool
    {
        if (ContestNotices::person($campaign->id, $sender)->exists()) {
            return true;
        }
        $account = self::availableAccount($campaign->id, $entries);
        if (! $account) {
            return false;
        }
        DB::table('growth_contest_links')->upsert(
            [['campaign_id' => $campaign->id, 'sender' => $sender, 'account_id' => $account]],
            ['campaign_id', 'sender'], ['account_id']
        );

        return true;
    }

    public static function token(object $campaign, int $sender): string
    {
        $body = $campaign->id.'_'.$sender;
        $signature = hash_hmac('sha256', 'contest:'.$campaign->setting_id.':'.$body, config('app.key'));

        return 'fc_'.$body.'_'.substr($signature, 0, 24);
    }

    public static function enter(UserBotSetting $bot, UserBotSession $session, string $token, ?bool $joined): void
    {
        if (! $session->wasRecentlyCreated || $session->setting_id != $bot->id || ! preg_match('/^fc_(\d+)_(\d+)_([0-9a-f]{24})$/D', $token, $parts)) {
            return;
        }
        $sender = (int) $parts[2];
        $recipient = (int) $session->telegram_user_id;
        if (! $sender || ! $recipient || $recipient != $session->telegram_chat_id || $sender == $bot->owner_telegram_chat_id || $recipient === $sender || $recipient == $bot->owner_telegram_chat_id) {
            return;
        }

        DB::transaction(function () use ($bot, $session, $sender, $recipient, $parts, $joined, $token) {
            $campaign = Campaigns::owned($bot)->lockForUpdate()->find($parts[1]);
            if (! $campaign || ! hash_equals(self::token($campaign, $sender), $token)
                || ! self::running($campaign) || ! Campaigns::available($bot)) {
                return;
            }
            $rules = Campaigns::rules($campaign);
            if ($rules['criterion'] === 'join' && ($joined !== false || ! self::channel($bot)
                || $rules['channel'] !== self::channel($bot))) {
                return;
            }

            if (DB::table('growth_contest_entries')->where(['campaign_id' => $campaign->id, 'recipient' => $recipient])->exists()) {
                return;
            }
            // Bind one linked account only on the first valid referral, never on page view.
            $reward = ReferralRewards::enabled($rules);
            if ($reward && (!DB::table('growth_contest_links')->where(['campaign_id'=>$campaign->id,'sender'=>$sender])
                ->whereNotNull('reward_snapshot')->exists() || DB::table('growth_contest_entries')
                ->where(['campaign_id'=>$campaign->id, 'recipient'=>$sender, 'sender'=>$recipient])->exists())) return;
            $person = ContestNotices::person($campaign->id, $sender)->first();
            if (! $person) {
                $account = DB::table('growth_contest_links')
                    ->where(['campaign_id' => $campaign->id, 'sender' => $sender])->value('account_id');
                if (! $account || DB::table(ContestNotices::TABLE)->where(['campaign_id' => $campaign->id, 'account_id' => $account])->exists()) {
                    if ($reward) return;
                    // Legacy links and shared accounts can still use another valid linked account.
                    $owner = UserBotSession::where(['setting_id' => $bot->id, 'telegram_user_id' => $sender, 'telegram_chat_id' => $sender, 'is_logged_in' => 1])->first();
                    if (! $owner) {
                        return;
                    }
                    $entries = (new \App\Services\UserBot\BotAccounts($bot, $owner))->entries();
                    $account = self::availableAccount($campaign->id, $entries);
                }
                if (! $account) {
                    return;
                }
                DB::table(ContestNotices::TABLE)->insert(['campaign_id' => $campaign->id, 'sender' => $sender, 'account_id' => $account, 'end_due' => $reward ? null : $campaign->ends]);
                if (!$reward) DB::table('growth_contest_links')->where(['campaign_id' => $campaign->id, 'sender' => $sender])->delete();
            }
            DB::table('growth_contest_entries')->insertOrIgnore([
                'campaign_id' => $campaign->id, 'setting_id' => $bot->id, 'owner_id' => $bot->owner_id,
                'sender' => $sender, 'recipient' => $recipient, 'session_id' => $session->id, 'created_at' => now(),
                'reward_due' => $reward && $rules['criterion']==='purchase' ? min(time()+3600, $campaign->ends) : null,
            ]);
        }, 3);
    }

    private static function running(object $campaign): bool
    {
        return self::isContest(Campaigns::rules($campaign)) && $campaign->active
            && $campaign->starts <= time() && time() < $campaign->ends;
    }

    public static function joined(UserBotSetting $bot, UserBotSession $session): void
    {
        if (! self::channel($bot) || ! Campaigns::available($bot) || ! Schema::hasTable('growth_contest_entries')) {
            return;
        }
        $pending = DB::table('growth_contest_entries')->where([
            'setting_id' => $bot->id, 'session_id' => $session->id, 'recipient' => $session->telegram_user_id,
        ])->whereNull('verified_at');
        $id = (clone $pending)->latest('id')->value('campaign_id');
        if (! $id) {
            return;
        }

        DB::transaction(function () use ($bot, $id, $pending) {
            $campaign = Campaigns::owned($bot)->lockForUpdate()->find($id);
            if (! $campaign || ! self::running($campaign)) {
                return;
            }
            $rules = Campaigns::rules($campaign);
            if ($rules['criterion'] === 'join' && $rules['channel'] === self::channel($bot)) {
                $entry = (clone $pending)->where('campaign_id', $id)->first();
                if ($entry && ReferralRewards::enabled($rules)) {
                    (clone $pending)->where('id', $entry->id)->whereNull('joined_at')
                        ->update(['joined_at'=>time(), 'reward_due'=>time()+86400]);
                    return;
                }
                if ($entry && (clone $pending)->where('id', $entry->id)->update(['verified_at' => now()->format('Y-m-d H:i:s.u')])) {
                    ContestNotices::credited($campaign, $entry->sender);
                }
            }
        }, 3);
    }

    // The order callback and end-of-period reconciliation use the same first successful sale.
    public static function purchased(int $setting, int $session): void
    {
        if (! Schema::hasTable('growth_contest_entries')) {
            return;
        }
        $id = DB::table('growth_contest_entries')->where(['setting_id' => $setting, 'session_id' => $session])
            ->whereNull('verified_at')->latest('id')->value('campaign_id');
        if ($id) {
            DB::transaction(function () use ($id, $session) {
                $campaign = DB::table('growth_campaigns')->lockForUpdate()->find($id);
                if ($campaign) {
                    self::syncSales($campaign, $session);
                }
            }, 3);
        }
    }

    public static function syncSales(object $campaign, ?int $session = null): void
    {
        $rules = Campaigns::rules($campaign);
        $reward = ReferralRewards::enabled($rules);
        if (($rules['criterion'] ?? '') !== 'purchase' || isset($rules['finalized_at']) || (!$reward && isset($rules['removed_at']))) {
            return;
        }
        // The live callback touches one new entrant. At close, also recheck credited
        // orders so that cancelled and refunded payments cannot decide the winners.
        $entries = DB::table('growth_contest_entries')->where('campaign_id', $campaign->id);
        $stale = !$reward && $session === null
            ? (clone $entries)->whereNotNull('order_id')->get(['id', 'order_id', 'verified_at'])->keyBy('id')->all()
            : [];
        $orders = Tools::orders($campaign->setting_id, $session)
            ->join('growth_contest_entries as e', function ($join) use ($campaign) {
                $join->on('e.session_id', '=', 'o.session_id')->where('e.campaign_id', $campaign->id);
            })
            ->where('o.order_type', 'buy_account')
            ->when($reward, fn ($q) => $q->whereNull('e.order_id'))
            ->when($reward || $session !== null, fn ($q) => $q->whereNull('e.verified_at'))
            ->select('e.id as entry_id', 'e.created_at as invited_at', 'o.id', 'o.payload', 'r.id as reservation')
            ->selectRaw('
                case when coalesce(r.activated_at, o.approved_at) > o.payment_confirmed_at
                     then coalesce(r.activated_at, o.approved_at) else o.payment_confirmed_at end as completed')
            ->orderBy('e.id')->orderBy('completed')->orderBy('o.id')->cursor();
        $seen = null;
        $changes = [];
        foreach ($orders as $order) {
            if ($seen === $order->entry_id || ! Tools::valid($order)) {
                continue;
            }
            $seen = $order->entry_id;
            $at = strtotime($order->completed);
            if ($at < strtotime($order->invited_at) || $at >= $campaign->ends || $at > time()) {
                continue;
            }
            foreach ($rules['periods'] as [$from, $until]) {
                if ($from <= $at && ($until === null || $at < $until)) {
                    if (($stale[$seen]->order_id ?? null) != $order->id || strtotime($stale[$seen]->verified_at) !== $at) {
                        $changes[$seen] = ['verified_at' => date('Y-m-d H:i:s', $at), 'order_id' => $order->id];
                    }
                    unset($stale[$seen]);
                    break;
                }
            }
        }
        foreach (array_chunk(array_keys($stale), 500) as $ids) {
            (clone $entries)->whereIn('id', $ids)->update(['verified_at' => null, 'order_id' => null]);
        }
        foreach ($changes as $id => $values) {
            if ($reward) {
                $row = (clone $entries)->where('id',$id)->whereNull('verified_at');
                $entry = (clone $row)->lockForUpdate()->first();
                if ($entry && $row->update($values + ['reward_due'=>null])) ReferralRewards::grant($campaign, $entry);
                continue;
            }
            (clone $entries)->where('id', $id)->update($values);
            if ($session !== null) {
                ContestNotices::credited($campaign, DB::table('growth_contest_entries')->where('id', $id)->value('sender'));
            }
        }
    }

    public static function standings(object $campaign)
    {
        $rules = Campaigns::rules($campaign);

        return DB::table('growth_contest_entries')->where('campaign_id', $campaign->id)
            ->whereNotNull('verified_at')->groupBy('sender')
            ->selectRaw('sender, count(*) as score, max(verified_at) as reached')
            ->havingRaw('count(*) >= ?', [$rules['threshold']])
            ->orderByDesc('score')->orderBy('reached')->orderBy('sender');
    }

    public static function leaders(object $campaign): array
    {
        $rules = Campaigns::rules($campaign);
        if (isset($rules['finalized_at'])) {
            return DB::table('growth_contest_prizes')->where('campaign_id', $campaign->id)
                ->orderBy('place')->get(['sender', 'place', 'score', 'amount', 'notice', 'delivered_at'])->all();
        }

        return self::standings($campaign)->limit(3)->get()->map(fn ($row, $i) => [
            'sender' => $row->sender, 'place' => $i + 1, 'score' => $row->score, 'amount' => $rules['prizes'][$i],
        ])->all();
    }
}
