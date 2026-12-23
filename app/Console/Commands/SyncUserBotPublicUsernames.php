<?php

namespace App\Console\Commands;

use App\Models\UserBotSetting;
use App\Services\UserBot\UserBotPublicLink;
use Illuminate\Console\Command;

class SyncUserBotPublicUsernames extends Command
{
    protected $signature = 'userbot:sync-public-usernames';

    protected $description = 'Find public usernames for enabled customer Telegram bots';

    public function handle(UserBotPublicLink $links): int
    {
        $saved = 0;
        $pending = 0;
        foreach (UserBotSetting::query()->where('is_enabled', true)->where('bot_token', '<>', '')
            ->whereNull('bot_username')->lazyById() as $setting) {
            if ($links->syncMissing($setting)) {
                $saved++;
            } else {
                $pending++;
            }
        }

        $this->info("Public bot usernames saved: {$saved}. Pending retry: {$pending}.");

        return self::SUCCESS;
    }
}
