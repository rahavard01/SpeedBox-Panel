<?php

namespace App\Services\TelegramBroadcast;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TelegramSend
{
    public function send(string $token, string $method, array $data): array
    {
        try {
            $response = Http::connectTimeout(3)->timeout(7)->withOptions(['allow_redirects' => false])
                ->post("https://api.telegram.org/bot{$token}/{$method}", $data);
            return self::outcome($response->status(), $response->json());
        } catch (ConnectionException $error) {
            return self::connectionOutcome($error);
        }
    }

    public static function connectionOutcome(\Throwable $error): array
    {
        for ($cause = $error; $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof ConnectException
                && in_array($cause->getHandlerContext()['errno'] ?? null, [5, 6, 7], true)) {
                // DNS resolution or connect failed before sending a request.
                return ['state' => 'pending', 'error' => 'not_connected', 'retry_after' => 30];
            }
        }
        // A timeout can occur after Telegram accepted the message.
        return ['state' => 'uncertain', 'error' => 'connection', 'pause' => true];
    }

    public static function outcome(int $status, mixed $body): array
    {
        $body = is_array($body) ? $body : [];
        $code = $body['error_code'] ?? $status;

        if ($status === 429 || ($body['ok'] ?? null) === false && $code === 429) {
            return ['state' => 'pending', 'error' => 'rate_limit', 'retry_after' => max(1, (int) ($body['parameters']['retry_after'] ?? 30))];
        }
        if ($status >= 200 && $status < 300 && ($body['ok'] ?? null) === true
            && is_int($body['result']['message_id'] ?? null) && $body['result']['message_id'] > 0) {
            return ['state' => 'sent', 'message_id' => $body['result']['message_id']];
        }
        if ($status < 500 && ($body['ok'] ?? null) === false && in_array($code, [400, 401, 403, 404], true)) {
            $sourceGone = $code === 400 && str_contains(strtolower((string) ($body['description'] ?? '')), 'message to copy not found');
            return ['state' => $code === 403 ? 'blocked' : 'failed',
                'error' => $sourceGone ? 'source_message_missing' : 'telegram_'.$code,
                'stop' => $code === 401 || $sourceGone];
        }
        return ['state' => 'uncertain', 'error' => 'telegram_unknown', 'pause' => true];
    }
}
