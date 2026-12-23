<?php

namespace App\Services\Growth;

use App\Models\UserBotSession;
use App\Models\UserBotSetting;
use App\Support\JalaliDateFormatter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class ReferralRewards
{
    public static function enabled(array $rules): bool
    {
        return FriendContest::isContest($rules) && ($rules['mode'] ?? '') === 'reward';
    }

    private static function link(int $campaign, int $sender)
    {
        return DB::table('growth_contest_links')->where(['campaign_id' => $campaign, 'sender' => $sender]);
    }

    // Bind the service and tariff before sharing. Logging out cannot erase the attribution.
    public static function issue(UserBotSetting $bot, UserBotSession $session, object $campaign): ?array
    {
        $sender = (int) $session->telegram_user_id;
        $link = self::link($campaign->id, $sender);
        if ($saved = (clone $link)->value('reward_snapshot')) {
            return json_decode($saved, true)['rules'];
        }
        $plans = Campaigns::plans([], $bot);
        $choices = Gifts::owned($bot, $session);

        return DB::transaction(function () use ($campaign, $sender, $link, $bot, $session, $plans, $choices) {
            $c = Campaigns::owned($bot)->lockForUpdate()->find($campaign->id);
            if (! $c || ! $c->active || $c->revision != $campaign->revision || $c->ends <= time()) {
                return null;
            }
            if ($saved = (clone $link)->value('reward_snapshot')) {
                return json_decode($saved, true)['rules'];
            }
            foreach ($choices as $entry) {
                if (! FriendContest::availableAccount($c->id, collect([$entry]))) {
                    continue;
                }
                try {
                    $rate = Campaigns::sourceRate($bot, $entry->user, $plans);
                } catch (\DomainException) {
                    continue;
                }
                $rules = Campaigns::rules($c);
                $service = $entry->user->service_type ?? 'v2ray';
                $r = ['service' => $service, 'criterion' => $rules['criterion'],
                    'reward' => $service === 'smartdns' ? $rules['dns_reward'] : $rules['reward']];
                $amounts = Campaigns::amounts($r + ['hours' => 0, 'mb' => 0], $rate);
                $snapshot = ['rules' => $r, 'referral_v2' => true, 'pay_as_used' => true,
                    'sender' => $sender, 'session' => $session->id, 'sender_key' => Gifts::key($session), 'amounts' => $amounts,
                    'percent' => $bot->owner_type === 'admin' ? 0 : 100, 'panel_rate' => $rate];
                DB::table('growth_contest_links')->updateOrInsert(['campaign_id' => $c->id, 'sender' => $sender],
                    ['account_id' => $entry->user->id, 'reward_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);

                return $r;
            }

            return null;
        }, 3);
    }

    // The entry is locked and verified in the same transaction. No trial or gift link is created.
    public static function grant(object $campaign, object $entry): void
    {
        $link = self::link($campaign->id, $entry->sender)->first();
        $snap = json_decode($link->reward_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $hash = hash('sha256', 'referral:'.$entry->id);
        DB::table('growth_gifts')->insert([
            'referral_entry_id' => $entry->id, 'campaign_id' => $campaign->id, 'setting_id' => $campaign->setting_id,
            'owner_id' => $campaign->owner_id, 'month' => JalaliDateFormatter::format(now(), 'Y-m'),
            'sender' => $snap['session'], 'sender_key' => $snap['sender_key'], 'source_id' => $link->account_id,
            'snapshot' => $link->reward_snapshot, 'secret_hash' => hash('sha256', random_bytes(32)), 'request_hash' => $hash,
            'state' => 'pending', 'expires' => $campaign->ends, 'next_check' => time(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function valid(object $gift): bool
    {
        $entry = DB::table('growth_contest_entries')->where(['campaign_id' => $gift->campaign_id,
            'setting_id' => $gift->setting_id, 'owner_id' => $gift->owner_id])->whereNotNull('verified_at')->find($gift->referral_entry_id);
        if (! $entry) {
            return false;
        }
        if (! $entry->order_id) {
            return (bool) $entry->joined_at;
        }
        $order = Tools::orders($gift->setting_id, $entry->session_id)->where('o.id', $entry->order_id)
            ->where('o.order_type', 'buy_account')->first();

        return $order && Tools::valid($order);
    }

    public static function membership(UserBotSetting $bot, string $channel, int $user, int $timeout = 15): ?bool
    {
        try {
            $response = Http::timeout($timeout)->post("https://api.telegram.org/bot{$bot->bot_token}/getChatMember",
                ['chat_id' => $channel, 'user_id' => $user]);
            if (! $response->successful() || ! $response->json('ok')) {
                return null;
            }

            return match ($response->json('result.status')) {
                'creator', 'administrator', 'member' => true,
                'left', 'kicked' => false,
                'restricted' => $response->json('result.is_member'),
                default => null,
            };
        } catch (\Throwable) {
            return null;
        }
    }

    public static function run(): void
    {
        $deadline = microtime(true) + 20;
        $queue = DB::table('growth_contest_entries')->where('reward_due', '<=', time())
            ->orderBy('reward_due')->limit(100)->get();
        foreach ($queue as $job) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $row = DB::table('growth_contest_entries')->where('id', $job->id)->whereNull('verified_at');
            $lease = time() + 300;
            if (! (clone $row)->where('reward_due', $job->reward_due)->update(['reward_due' => $lease])) {
                continue;
            }
            try {
                $c = DB::table('growth_campaigns')->find($job->campaign_id);
                $bot = UserBotSetting::where('owner_id', $job->owner_id)->where('is_enabled', true)->find($job->setting_id);
                if (! $bot || ! $c || ! self::enabled($rules = Campaigns::rules($c))) {
                    continue;
                }
                // Network calls must stay outside wallet and campaign locks.
                if ($rules['criterion'] === 'join') {
                    if (! $job->joined_at || $job->joined_at + 86400 > time()) {
                        continue;
                    }
                    $member = self::membership($bot, $rules['channel'], $job->recipient, 5);
                    if ($member === null) {
                        continue;
                    }
                } else {
                    $member = null;
                }
                DB::transaction(function () use ($bot, $c, $row, $member, $lease, $job) {
                    $campaign = Campaigns::owned($bot)->lockForUpdate()->find($c->id);
                    $pending = (clone $row)->where('reward_due', $lease);
                    if (! $campaign || ! (clone $pending)->lockForUpdate()->first()) {
                        return;
                    }
                    if ($member === null) {
                        FriendContest::syncSales($campaign, $job->session_id);
                        $pending->update(['reward_due' => time() < $campaign->ends ? min(time() + 86400, $campaign->ends) : null]);
                    } elseif ($member) {
                        $pending->update(['verified_at' => now(), 'reward_due' => null]);
                        self::grant($campaign, $job);
                    } else {
                        $pending->update(['reward_due' => null]);
                    }
                }, 3);
            } catch (\Throwable $e) {
                Log::warning('growth.reward', ['entry' => $job->id, 'error' => $e::class]);
            }
        }
    }
}
