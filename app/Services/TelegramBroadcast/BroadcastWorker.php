<?php

namespace App\Services\TelegramBroadcast;

use App\Models\UserBotSetting;
use App\Services\TelegramConfig;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BroadcastWorker
{
    public function __construct(private TelegramSend $telegram) {}

    public function run(int $seconds = 7): void
    {
        $until = microtime(true) + $seconds;
        $due = $this->due()->orderBy('available_at')->orderBy('id')->limit(20)->get();
        foreach ($due as $campaign) {
            if (microtime(true) >= $until) {
                break;
            }
            $owner = (string) Str::uuid();
            if (!$this->due()->where('id', $campaign->id)->update([
                'lease_owner' => $owner, 'lease_until' => time() + 90,
            ])) {
                continue;
            }

            try {
                // The candidate can be stale if a different worker prepared it
                // between our due query and acquisition of the lease.
                $current = $this->owned($campaign, $owner)->first();
                if ($current) $this->deliver($current, $owner, $until);
            } finally {
                $this->owned($campaign, $owner)->where('available_at', '<=', time())
                    ->update(['available_at' => time()]);
                $this->owned($campaign, $owner)->update(['lease_owner' => null, 'lease_until' => 0]);
            }
        }
    }

    public function hasDueCampaigns(): bool
    {
        return $this->due()->exists();
    }

    private function due(): Builder
    {
        return DB::table(BroadcastQueue::CAMPAIGNS)->whereNull('finished_at')
            ->where('available_at', '<=', time())->where('lease_until', '<=', time());
    }

    private function owned(object $campaign, string $owner): Builder
    {
        return DB::table(BroadcastQueue::CAMPAIGNS)->where('id', $campaign->id)->where('lease_owner', $owner);
    }

    private function recipients(object $campaign): Builder
    {
        return DB::table(BroadcastQueue::RECIPIENTS)->where('broadcast_id', $campaign->id);
    }

    private function deliver(object $campaign, string $owner, float $until): void
    {
        $payload = json_decode($campaign->payload, true, flags: JSON_THROW_ON_ERROR);
        // A dead worker may have sent a message without saving its outcome.
        $this->recipients($campaign)->where('state', 'sending')
            ->update(['state' => 'uncertain', 'error' => 'worker_interrupted']);

        if (!$campaign->prepared) {
            $this->prepare($campaign, $owner, $payload);
        }

        $token = $campaign->audience === 'users'
            ? UserBotSetting::whereKey($campaign->scope_id)->value('bot_token')
            : TelegramConfig::token();
        if (!$token || !hash_equals($campaign->bot_key, hash('sha256', $token))) {
            $this->recipients($campaign)->where('state', 'pending')->update(['state' => 'failed', 'error' => 'token_changed']);
            $this->finish($campaign, $owner, $payload, null);
            return;
        }

        $copy = isset($payload['message_id']);
        $nextSlot = 0.0;
        $recipients = $this->recipients($campaign)->where('state', 'pending')->orderBy('id')->limit(120)->get();
        foreach ($recipients as $recipient) {
            if (microtime(true) >= $until) {
                return;
            }
            // Per bot, leave room for interactive replies under Telegram's free limit.
            $wait = $nextSlot - microtime(true);
            if ($wait > 0) {
                usleep((int) ($wait * 1_000_000));
            }
            $row = $this->recipients($campaign)->where('id', $recipient->id);
            $claimed = DB::transaction(function () use ($campaign, $owner, $row, $recipient) {
                if (!$this->owned($campaign, $owner)->where('lease_until', '>', time())->lockForUpdate()->first()) {
                    return false;
                }
                return (clone $row)->where('state', 'pending')->update([
                    'state' => 'sending', 'attempts' => $recipient->attempts + 1,
                ]) === 1;
            });
            if (!$claimed) {
                return;
            }
            $nextSlot = microtime(true) + .075;
            $result = $this->telegram->send($token, $copy ? 'copyMessage' : 'sendMessage', [
                'chat_id' => $recipient->chat_id,
                ...($copy ? [
                    'from_chat_id' => $payload['from_chat_id'], 'message_id' => $payload['message_id'],
                ] : ['text' => $payload['text'], 'disable_web_page_preview' => true]),
            ]);
            $delay = $result['retry_after'] ?? null;
            $pause = !empty($result['pause']);
            $state = $delay && $recipient->attempts >= 5 ? 'failed' : $result['state'];

            DB::transaction(function () use ($row, $campaign, $owner, $result, $delay, $pause, $state) {
                if (!$this->owned($campaign, $owner)->lockForUpdate()->first()) {
                    return;
                }
                (clone $row)->where('state', 'sending')->update([
                    'state' => $state,
                    'message_id' => $result['message_id'] ?? null,
                    'error' => $result['error'] ?? null,
                ]);
                if ($delay || $pause || $campaign->outages) {
                    $outages = $pause ? min(5, $campaign->outages + 1) : 0;
                    $this->owned($campaign, $owner)->update([
                        'available_at' => time() + ($delay ? $delay + 1 : ($pause ? 15 * (2 ** $outages) : 0)),
                        'outages' => $outages,
                    ]);
                    $campaign->outages = $outages;
                }
            });
            if ($delay || $pause) {
                return;
            }
            if (!empty($result['stop'])) {
                $this->recipients($campaign)->where('state', 'pending')->update(['state' => 'failed', 'error' => $result['error']]);
                break;
            }
        }
        if (!$this->recipients($campaign)->where('state', 'pending')->exists()) {
            $this->finish($campaign, $owner, $payload, $token);
        }
    }

    private function prepare(object $campaign, string $owner, array $payload): void
    {
        $exclude = $payload['from_chat_id'] ?? $payload['excluded'];
        if ($campaign->audience === 'users') {
            $select = DB::table('user_bot_sessions')->where('id', '<=', $campaign->session_limit)
                ->where('setting_id', $campaign->scope_id)->whereNotNull('telegram_chat_id')
                ->when($exclude !== '', fn (Builder $q) => $q->where('telegram_chat_id', '<>', $exclude))
                ->select('telegram_chat_id');
        } else {
            $select = DB::table('panel_bot_sessions')->where('panel_bot_sessions.id', '<=', $campaign->session_limit)
                ->whereNotNull('panel_bot_sessions.chat_id')->select('panel_bot_sessions.chat_id');
            if ($campaign->audience === 'partners_webhook') {
                $select->join('panel_users as u', 'u.id', '=', 'panel_bot_sessions.panel_user_id')
                    ->where('panel_bot_sessions.chat_id', '<>', $exclude)
                    ->where('u.role', '<>', 1)->whereNotNull('u.telegram_user_id');
            } else {
                $select->where(fn (Builder $q) => $q->whereNull('panel_user_id')->orWhere('panel_user_id', '<>', $campaign->scope_id));
            }
        }

        DB::transaction(function () use ($campaign, $owner, $select) {
            if (!$this->owned($campaign, $owner)->lockForUpdate()->first()) {
                return;
            }
            DB::table(BroadcastQueue::RECIPIENTS)->insertUsing(['chat_id', 'broadcast_id'],
                $select->selectRaw('? as broadcast_id', [$campaign->id])->distinct());
            $this->owned($campaign, $owner)->update(['prepared' => true]);
        }, 3);
    }

    private function finish(object $campaign, string $owner, array $payload, ?string $token): void
    {
        $counts = BroadcastReport::counts((int) $campaign->id);
        if (!$this->owned($campaign, $owner)->update([
            'finished_at' => time(), 'payload' => null, 'result_counts' => json_encode($counts, JSON_THROW_ON_ERROR),
        ])) {
            return;
        }
        if ($token && isset($payload['from_chat_id'])) {
            $this->telegram->send($token, 'sendMessage', [
                'chat_id' => $payload['from_chat_id'], 'text' => BroadcastReport::summary($counts),
                'reply_markup' => $payload['keyboard'],
            ]);
        }
    }
}
