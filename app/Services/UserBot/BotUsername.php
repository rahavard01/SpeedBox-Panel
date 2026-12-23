<?php

namespace App\Services\UserBot;

use App\Models\{UserBotAccount, UserBotOrder, UserBotSession, UserBotSetting};
use App\Services\{AccountIdentityOperations, BotAccountMessages, PanelAccountOwnership};
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{DB, Schema};

final class BotUsername
{
    public const AUTO = '🔀 انتخاب خودکار';
    public const ASK = '👤 لطفاً نام کاربری دلخواه خود را وارد کنید.';
    public const EDIT = '✏️ تغییر نام کاربری';
    public const CONFIRM = '✅ تأیید';
    public const CANCEL = '❌ انصراف';

    public static function open(Builder $query): Builder
    {
        return $query->whereNotIn('status', ['done', 'rejected', 'failed', 'expired', 'cancelled', 'invalid'])
            ->where(fn ($q) => $q->where('status', '!=', 'card_waiting_payment')
                ->orWhere('offer_receipt_deadline', '>', now())
                ->orWhere('card_sms_expires_at', '>', now()->subMinutes(12)))
            ->where(fn ($q) => $q->whereNotIn('status', ['crypto_pending', 'crypto_checking'])
                ->orWhere('crypto_expires_at', '>', now()));
    }

    // All writers take the panel owner lock before checking a requested name.
    public static function held(string $email, ?int $except = null): bool
    {
        if (!Schema::hasColumn('user_bot_orders', 'requested_email')) return false;
        $q = self::open(DB::table('user_bot_orders')->where('requested_email', strtolower($email)))
            ->when($except, fn ($q) => $q->where('id', '!=', $except));
        return $q->lockForUpdate()->first(['id']) !== null;
    }

    public static function requested(string $input, string $code): ?string
    {
        if ($input === self::AUTO) return null;
        if (trim($code) === '') throw new \DomainException('کد پنل مشخص نیست.');
        return self::available($input, trim($code).'.com');
    }

    private static function available(string $input, string $domain): string
    {
        $name = strtolower(trim($input));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/D', $name)) {
            throw new \DomainException('نام کاربری باید با حرف انگلیسی یا عدد شروع شود. فقط حروف انگلیسی، عدد، خط تیره و زیرخط مجاز است.');
        }
        $email = $name.'@'.$domain;
        if (strlen($name) > 32 || strlen($email) > 64) throw new \DomainException('نام کاربری طولانی است. حداکثر ۳۲ کاراکتر وارد کنید.');
        if (DB::table('panel_users')->whereRaw('LOWER(TRIM(code)) = ?', [$name])->exists()
            || DB::table('v2_user')->where('email', $email)->lockForUpdate()->first(['id'])
            || self::held($email)) {
            throw new \DomainException('این نام کاربری در دسترس نیست. نام دیگری وارد کنید.');
        }
        return $email;
    }

    public static function bindOrder(UserBotOrder $order): void
    {
        if (!Schema::hasColumn('user_bot_orders', 'requested_email')) return;
        if ($order->order_type === 'buy_account') {
            $order->account_email = null;
            if (!$order->requested_email) return;
            $setting = UserBotSetting::findOrFail($order->setting_id);
            $code = DB::table('panel_users')->where('id', $setting->owner_id)->lockForUpdate()->value('code');
            $email = self::requested(explode('@', $order->requested_email)[0], (string) $code);
            if (!$email || $email !== $order->requested_email) throw new \DomainException('کد پنل تغییر کرده است. دوباره تلاش کنید.');
            $order->requested_email = strtolower($email);
            return;
        }
        if (!in_array($order->order_type, ['renew_account', 'buy_traffic'], true)) return;
        $account = DB::table('v2_user')->where('email', $order->account_email)->lockForUpdate()->first();
        $session = UserBotSession::where('setting_id', $order->setting_id)->find($order->session_id);
        $setting = UserBotSetting::find($order->setting_id);
        $link = $account && $session ? UserBotAccount::where('session_id', $session->id)->where('user_id', $account->id)->first() : null;
        if (!$link || !$setting || !BotAccounts::valid($link, $account, $setting)
            || (int) ($session->account_snapshot['id'] ?? 0) !== $link->user_id) {
            throw new \DomainException('دسترسی به این اکانت معتبر نیست. دوباره وارد شوید.');
        }
        $order->target_user_id = $link->user_id;
    }

    public static function prompt(object $account): string
    {
        return BotAccountMessages::identity($account)."\n\nلطفاً نام کاربری جدید را وارد کنید.";
    }

    public static function propose(object $account, string $name): string
    {
        [$local, $domain] = array_pad(explode('@', $account->email, 2), 2, '');
        if (!$domain || DB::table('panel_users')->whereRaw('LOWER(TRIM(code)) = ?', [strtolower($local)])->exists()) {
            throw new \DomainException('امکان تغییر این نام کاربری وجود ندارد.');
        }
        if (strtolower($local) === strtolower(trim($name))) throw new \DomainException('نام کاربری جدید با نام فعلی یکسان است.');
        if (AccountIdentityOperations::hasOpenBotOrders($account)) throw new \DomainException('ابتدا سفارش در جریان این اکانت را تعیین تکلیف کنید.');
        return self::available($name, $domain);
    }

    public static function confirmation(object $account, string $email): string
    {
        $newUsername = e(\App\Services\AnyConnectService::displayUsername($email));
        $note = in_array($account->service_type ?? '', ['anyconnect', 'ikev2', 'l2tp'], true)
            ? "\n\n⚠️ پس از تغییر، نام کاربری جدید را در برنامهٔ اتصال وارد کنید." : '';
        return BotAccountMessages::serviceRow(BotAccountMessages::service($account))
            ."\n👤 نام کاربری فعلی: <code>".BotAccountMessages::username($account)."</code>"
            ."\n👤 نام کاربری جدید: <code>".$newUsername.'</code>'
            .$note."\n\nآیا از تغییر نام کاربری اطمینان دارید؟";
    }

    public static function change(int $id, string $before, string $email, object $actor, ?UserBotAccount $link = null): string
    {
        return DB::transaction(function () use ($id, $before, $email, $actor, $link) {
            $owner = DB::table('panel_users')->where('id', $link ? $actor->owner_id : $actor->id)->lockForUpdate()->first();
            $account = DB::table('v2_user')->where('id', $id)->lockForUpdate()->first();
            $valid = $owner && $account && $account->email === $before;
            if ($valid && $link) {
                $saved = UserBotAccount::where('session_id', $link->session_id)->lockForUpdate()->find($link->id);
                $valid = $saved && BotAccounts::valid($saved, $account, $actor);
            } elseif ($valid) {
                $valid = (int) $owner->role === 1 || PanelAccountOwnership::unambiguous($before, $owner);
            }
            if (!$valid || self::propose($account, explode('@', $email)[0]) !== $email) {
                throw new \DomainException('اطلاعات اکانت تغییر کرده است. دوباره تلاش کنید.');
            }
            try {
                DB::table('v2_user')->where('id', $id)->update(['email' => $email, 'updated_at' => time()]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                throw new \DomainException('این نام کاربری قبلاً استفاده شده است.');
            }
            $after = DB::table('v2_user')->find($id);
            \App\Services\AnyConnectService::queue($after);
            if (\App\Services\IpsecService::type($after)) app(\App\Services\IpsecService::class)->provision($after);
            AccountIdentityOperations::syncBotSessions($account, $after);
            AccountIdentityOperations::audit($account, $link ? null : $owner, 'edit', [
                'source' => $link ? 'user_bot' : 'partner_bot', 'session_id' => $link?->session_id,
                'changes' => ['email' => ['before' => $before, 'after' => $email]],
            ]);
            return "✅ نام کاربری با موفقیت تغییر کرد.\n\n".BotAccountMessages::identity($after);
        }, 3);
    }
}
