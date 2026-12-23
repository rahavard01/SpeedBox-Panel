<?php

namespace App\Services\TelegramBroadcast;

use App\Models\{PanelBotSession, UserBotSession};
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class BroadcastQueue
{
    public const BOTS = 'speedbox_broadcast_bots';
    public const CAMPAIGNS = 'speedbox_broadcasts';
    public const RECIPIENTS = 'speedbox_broadcast_recipients';

    public function seen(string $token, string $chatId, int $messageId, int $updateId = 0): bool
    {
        return $messageId > 0 && $this->seenRequest(hash('sha256', $token), $this->sourceKey($chatId, $messageId), $updateId);
    }

    public function webhook(
        string $token,
        string $audience,
        int $scope,
        UserBotSession|PanelBotSession $session,
        string $waiting,
        array $reset,
        string $chatId,
        int $messageId,
        int $updateId,
        array $keyboard,
    ): string {
        $key = $this->sourceKey($chatId, $messageId);
        return $this->withBot($token, function (string $bot) use ($key, $audience, $scope, $session, $waiting, $reset, $chatId, $messageId, $updateId, $keyboard) {
            if ($this->seenRequest($bot, $key, $updateId)) {
                return 'duplicate';
            }

            // The state change and insert must commit together. Session may have
            // been cancelled or consumed by a simultaneous webhook.
            if (!$session->newQuery()->whereKey($session->id)->where('state', $waiting)->update($reset)) {
                return 'duplicate';
            }

            if ($this->campaigns($bot)->whereNull('finished_at')->exists()) {
                // Keep a receipt for this rejected Telegram message too.
                $this->insert($bot, $audience, $scope, $key, null, [], true, $updateId);
                return 'busy';
            }

            $this->insert($bot, $audience, $scope, $key, null, [
                'from_chat_id' => $chatId,
                'message_id' => $messageId,
                'keyboard' => $keyboard,
            ], updateId: $updateId);
            return 'queued';
        });
    }

    public function panel(string $token, string $audience, int $scope, string $text, string $excluded, ?string $requestId): ?int
    {
        $panelKey = hash('sha256', serialize([$audience, $scope, $text]));
        $key = $requestId ? hash('sha256', serialize(['panel', $audience, $scope, $requestId])) : null;
        return $this->withBot($token, function (string $bot) use ($audience, $scope, $text, $excluded, $panelKey, $key) {
            $existing = $key
                ? $this->campaigns($bot)->where('request_key', $key)->first(['id', 'panel_key'])
                : $this->campaigns($bot)->where('panel_key', $panelKey)
                    ->where(fn (Builder $q) => $q->whereNull('finished_at')->orWhere('created_at', '>=', time() - 120))
                    ->orderByDesc('id')->first(['id', 'panel_key']);

            if ($existing) {
                return $existing->panel_key === $panelKey ? (int) $existing->id : null;
            }
            if ($this->campaigns($bot)->whereNull('finished_at')->exists()) {
                return null;
            }
            return $this->insert($bot, $audience, $scope, $key, $panelKey, [
                'text' => $text,
                'excluded' => $excluded,
            ]);
        });
    }

    public function webhookReply(string $result, string $chatId, array $keyboard, bool $partners = false): array
    {
        if ($result === 'duplicate') {
            return ['ok' => true];
        }

        // Telegram can execute a Bot API method from the HTTP response itself.
        // No outbound API call is made inside either webhook.
        return [
            'method' => 'sendMessage',
            'chat_id' => $chatId,
            'reply_markup' => $keyboard,
            'text' => $result === 'queued'
                ? BroadcastReport::progress($partners)
                : '⏳ ارسال گروهی دیگری در حال انجام است. پس از پایان آن دوباره تلاش کنید.',
        ];
    }

    private function withBot(string $token, callable $action): mixed
    {
        $bot = hash('sha256', $token);
        DB::table(self::BOTS)->insertOrIgnore(['bot_key' => $bot]);

        return DB::transaction(function () use ($bot, $action) {
            DB::table(self::BOTS)->where('bot_key', $bot)->lockForUpdate()->first();
            return $action($bot);
        }, 3);
    }

    private function seenRequest(string $bot, string $key, int $updateId): bool
    {
        if ($this->campaigns($bot)->where('request_key', $key)->exists()) {
            return true;
        }

        // Telegram can choose a fresh starting ID after a week without updates.
        return $updateId > 0 && $this->campaigns($bot)->where('telegram_update_id', $updateId)
            ->where('created_at', '>', time() - 7 * 86400)->exists();
    }

    private function sourceKey(string $chatId, int $messageId): string
    {
        // This pair remains unique even if Telegram resets update numbering.
        return hash('sha256', serialize(['telegram', $chatId, $messageId]));
    }

    private function campaigns(string $bot): Builder
    {
        return DB::table(self::CAMPAIGNS)->where('bot_key', $bot);
    }

    private function insert(string $bot, string $audience, int $scope, ?string $requestKey, ?string $panelKey, array $payload, bool $finished = false, int $updateId = 0): int
    {
        $now = time();

        return DB::table(self::CAMPAIGNS)->insertGetId([
            'bot_key' => $bot,
            'request_key' => $requestKey,
            'telegram_update_id' => $updateId > 0 ? $updateId : null,
            'panel_key' => $panelKey,
            'audience' => $audience,
            'scope_id' => $scope,
            'session_limit' => $finished ? 0 : (int) DB::table($audience === 'users' ? 'user_bot_sessions' : 'panel_bot_sessions')->max('id'),
            'payload' => $finished ? null : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'available_at' => $now,
            'finished_at' => $finished ? $now : null,
        ]);
    }
}
