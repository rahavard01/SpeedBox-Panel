<?php

namespace App\Services\UserBot;

use App\Models\{UserBotAccount, UserBotSession, UserBotSetting};
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{DB, Schema};

final class BotWarningRecipient
{
    public static function candidates(): Builder
    {
        $query = DB::table('user_bot_sessions as sessions')
            ->join('user_bot_settings as settings', 'settings.id', '=', 'sessions.setting_id');
        if (Schema::hasTable('user_bot_accounts')) {
            return $query->join('user_bot_accounts as recipient', 'recipient.session_id', '=', 'sessions.id')
                ->join('v2_user as accounts', 'accounts.id', '=', 'recipient.user_id');
        }
        return $query->join('user_bot_sessions as recipient', 'recipient.id', '=', 'sessions.id')
            ->join('v2_user as accounts', 'accounts.email', '=', 'recipient.account_email');
    }

    public static function lookup(int $id): array
    {
        if (!Schema::hasTable('user_bot_accounts')) {
            $session = UserBotSession::find($id);
            return [$session, $session];
        }
        $link = UserBotAccount::find($id);
        return [$link ? UserBotSession::find($link->session_id) : null, $link];
    }

    public static function compose(UserBotSession $session, UserBotSetting $setting, UserBotAccount $link, string $message): array
    {
        $accounts = new BotAccounts($setting, $session);
        $user = DB::table('v2_user')->find($link->user_id);
        if (!$user || !BotAccounts::valid($link, $user, $setting)) throw new \DomainException('Invalid account');
        if ($link->alias) $message .= "\n🏷 نام نمایشی: <b>".e($link->alias).'</b>';
        // Never replace a keyboard that is being used for another transaction.
        if ($session->state) return [$message, null];
        $rows = [];
        foreach ([BotAccounts::RENEW, BotAccounts::TRAFFIC] as $action) {
            if ($accounts->allows($user, $action)) $rows[] = [BotAccountMenu::warningButton($user, $action)];
        }
        return [$message, UserBotKeyboard::reply([...$rows, [BotAccounts::MINE], [BotAccounts::BACK]])];
    }
}
