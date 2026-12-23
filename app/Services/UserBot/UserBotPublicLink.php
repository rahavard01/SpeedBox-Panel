<?php

namespace App\Services\UserBot;

use App\Models\UserBotSetting;
use App\Services\PanelAccountOwnership;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

final class UserBotPublicLink
{
    public function forAccount(string $email): ?string
    {
        return $this->forOwner(PanelAccountOwnership::owner($email));
    }

    public function forOwner(?object $owner): ?string
    {
        if (!$owner || !Schema::hasColumn('user_bot_settings', 'bot_username')) {
            return null;
        }

        $username = $this->validUsername(UserBotSetting::query()
            ->where('owner_type', (int) $owner->role === 1 ? 'admin' : 'partner')
            ->where('owner_id', $owner->id)
            ->where('is_enabled', true)
            ->where('bot_token', '<>', '')
            ->value('bot_username'));

        return $username === null ? null : 'https://t.me/'.$username;
    }

    public function lookupUsername(?string $token): ?string
    {
        $token = trim((string) $token);
        if (!preg_match('/\A[0-9]+:[A-Za-z0-9_-]+\z/', $token)) {
            return null;
        }

        try {
            $response = Http::connectTimeout(2)->timeout(4)->get("https://api.telegram.org/bot{$token}/getMe");
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() && $response->json('ok') === true && $response->json('result.is_bot') === true
            ? $this->validUsername($response->json('result.username'))
            : null;
    }

    public function syncMissing(UserBotSetting $setting): bool
    {
        if (!$setting->is_enabled || $setting->bot_username !== null) {
            return false;
        }

        $username = $this->lookupUsername($setting->bot_token);
        return $username !== null && UserBotSetting::query()
            ->whereKey($setting->getKey())
            ->where('is_enabled', true)
            ->where('bot_token', $setting->bot_token)
            ->whereNull('bot_username')
            ->update(['bot_username' => $username]) === 1;
    }

    private function validUsername(mixed $username): ?string
    {
        return is_string($username) && preg_match('/\A[A-Za-z0-9_]{1,32}\z/', $username) ? $username : null;
    }
}
