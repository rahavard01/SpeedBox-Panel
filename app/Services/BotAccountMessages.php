<?php

namespace App\Services;

use App\Support\JalaliDateFormatter;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class BotAccountMessages
{
    public const DIVIDER = "\n\n━━━━━━━━━━━━━━━\n\n";

    public const SERVICE_OPTIONS = [
        'v2ray' => '🌐 V2Ray', 'wireguard' => '🛡 WireGuard', 'anyconnect' => '🛡 AnyConnect',
        'openvpn' => '🛡 OpenVPN', 'ipsec' => '🛡 L2TP / IKEv2', 'outline' => '🛡 Outline', 'smartdns' => '🌐 Smart DNS',
    ];

    public static function serviceOption(string $type): string
    {
        return in_array($type, ['ikev2', 'l2tp'], true) ? 'ipsec' : $type;
    }

    public static function serviceOptions(array $types): array
    {
        return array_intersect_key(self::SERVICE_OPTIONS, array_flip(array_map(self::serviceOption(...), $types)));
    }

    public static function insufficientCredit(array $result): string
    {
        $summary = '';
        if (isset($result['total_price'], $result['balance_before'])) {
            $total = (int) $result['total_price'];
            $balance = (int) $result['balance_before'];
            $summary = "\n\n💰 مبلغ سفارش: <b>".self::money($total).'</b>'
                ."\n💳 اعتبار کیف پول: <b>".self::money($balance).'</b>'
                ."\n📌 کسری اعتبار: <b>".self::money(max(0, $total - $balance)).'</b>';
        }
        return "اعتبار شما کافی نیست".$summary."\n\nپس از افزایش اعتبار مجدداً تلاش کنید.";
    }

    public static function service(object $account): string
    {
        return SubscriptionServiceType::label(SubscriptionServiceType::of($account));
    }

    public static function serviceRow(string $name): string
    {
        return '🛡 سرویس: <b>'.e($name).'</b>';
    }

    /** Username values are returned HTML-escaped for existing message callers. */
    public static function username(object $account): string
    {
        if (self::serviceOption(SubscriptionServiceType::of($account)) === 'ipsec') {
            return e(IpsecService::username($account));
        }

        return e(self::anyConnect($account)['username']
            ?? str_replace(['@', '.com'], ['-', ''], (string) ($account->email ?? '')));
    }

    public static function userRow(object $account): string
    {
        $username = self::username($account);
        return $username !== '' ? "👤 نام کاربری: <code>{$username}</code>" : '';
    }

    public static function identity(object $account): string
    {
        return self::lines([self::serviceRow(self::service($account)), self::userRow($account)]);
    }

    public static function display(string $value): string
    {
        return e(str_replace(',', '٬', JalaliDateFormatter::persianDigits($value)));
    }

    public static function money(int|float $value): string
    {
        return self::display(number_format($value)).' تومان';
    }

    public static function bytes(int $bytes): string
    {
        $gb = $bytes >= 1073741824;
        $amount = $bytes / ($gb ? 1073741824 : 1048576);
        $precision = $amount > 0 && $amount < .01 ? 4 : 2;
        return self::display(str_replace('.', '٫', rtrim(rtrim(number_format($amount, $precision, '.', ''), '0'), '.')))
            .' '.($gb ? 'گیگابایت' : 'مگابایت');
    }

    public static function date(mixed $value): string
    {
        return SubscriptionValidity::hasExpiry($value)
            ? JalaliDateFormatter::forTelegram($value, 'H:i Y/m/d', '♾ بدون تاریخ انقضا')
            : '♾ بدون تاریخ انقضا';
    }

    public static function limit(object $account): string
    {
        return TariffConnectionPolicy::label(TariffConnectionPolicy::effective(
            SubscriptionServiceType::of($account), $account->device_limit ?? null, null));
    }

    public static function created(object $account, string $url, bool $gift = false): string
    {
        $type = SubscriptionServiceType::of($account);
        $connection = self::connection($account);
        $multi = !empty($connection['countries']);
        return self::sections([
            self::lines([
                $gift ? "✅ هدیه شما فعال شد\n" : "✅ اکانت شما با موفقیت ساخته شد\n", self::serviceRow(self::service($account)),
                $multi ? self::userRow($account) : '',
                self::planRow('🧩 طرح فعال', self::activePlanName($account)),
                '📦 ترافیک کل: <b>'.($type === 'smartdns' ? 'نامحدود' : self::bytes((int) ($account->transfer_enable ?? 0))).'</b>',
                '📅 تاریخ انقضا: <b>'.self::date($account->expired_at ?? null).'</b>',
                '🔒 محدودیت اتصال: <b>'.self::limit($account).'</b>',
            ]),
            self::lines([$multi ? '' : self::userRow($account), self::connectionRows($type, $connection, false)]),
            self::subscription($type, $url, $connection),
        ]);
    }

    public static function information(object $account, ?string $url, string $remaining, ?array $reserve): string
    {
        $type = SubscriptionServiceType::of($account);
        $total = (int) ($account->transfer_enable ?? 0);
        $used = (int) ($account->u ?? 0) + (int) ($account->d ?? 0);
        $connection = self::connection($account);
        return self::sections([
            self::lines([
                "🔰 <b>اطلاعات کاربری</b>\n", self::identity($account),
                self::planRow('🧩 طرح فعال', self::activePlanName($account)),
                $type === 'smartdns' ? '📦 ترافیک کل: <b>نامحدود</b>' : '📦 ترافیک کل: <b>'.self::bytes($total).'</b>',
                $type === 'smartdns' ? '' : '🔥 ترافیک مصرفی: <b>'.self::bytes($used).'</b>',
                $type === 'smartdns' ? '' : '✅ ترافیک باقی‌مانده: <b>'.self::bytes(max(0, $total - $used)).'</b>',
                '📅 تاریخ انقضا: <b>'.self::date($account->expired_at ?? null).'</b>',
                "🕒 زمان باقی‌مانده: <b>".e($remaining).'</b>',
                '🔒 محدودیت اتصال: <b>'.self::limit($account).'</b>',
            ]),
            $reserve ? self::reservationRows($account, $reserve) : '',
            self::connectionRows($type, $connection, true),
            self::subscription($type, (string) $url, $connection),
        ]);
    }

    public static function renewal(object $account, array $result, string $title): string
    {
        if (!empty($result['reserved'])) {
            return "✅ طرح رزرو شما با موفقیت ثبت شد\n\n".self::identity($account)."\n"
                .self::reservationRows($account, $result['reservation']);
        }

        return self::renewed("✅ اکانت شما با موفقیت تمدید شد", $account,
            $result['new_expired_at'] ?? $result['expired_at'] ?? $account->expired_at ?? null,
            '📅 تاریخ انقضای جدید', $title);
    }

    public static function activated(object $account): string
    {
        return self::renewed('✅ طرح رزرو شما با موفقیت فعال شد', $account, $account->expired_at ?? null, '📅 تاریخ انقضا');
    }

    public static function alreadyReserved(object $account, array $reserve): string
    {
        return self::lines(["⚠️ این اکانت دارای طرح رزرو فعال است.\n", self::identity($account),
            self::planRow('📦 طرح رزرو', $reserve['title']),
            "\nتا زمان فعال‌سازی یا لغو طرح رزرو، امکان ثبت طرح رزرو جدید وجود ندارد."]);
    }

    public static function reservationRows(object $account, array $reserve): string
    {
        $limit = TariffConnectionPolicy::effective(SubscriptionServiceType::of($account), $reserve['device_limit'] ?? null, null);
        return self::lines([
            self::planRow('📦 طرح رزرو', $reserve['title']),
            '📊 ترافیک: <b>'.(isset($reserve['traffic_gb'], $reserve['bot_traffic_suffix']) && SubscriptionServiceType::of($account) !== 'smartdns'
                ? self::bytes((int) round($reserve['traffic_gb'] * 1073741824)).e($reserve['bot_traffic_suffix'])
                : self::display($reserve['traffic_label'])).'</b>',
            '🔒 محدودیت اتصال: <b>'.TariffConnectionPolicy::label($limit).'</b>',
            "\n⏳ ".e($reserve['activation_label']),
        ]);
    }

    public static function reservationWarning(array $reserve): string
    {
        return self::planRow('📦 طرح رزرو', $reserve['title'])."\n\n⏳ ".e($reserve['activation_label']);
    }

    public static function trafficAdded(object $account, int $gb, bool $volume, string $note = ''): string
    {
        $remaining = max(0, (int) ($account->transfer_enable ?? 0) - (int) ($account->u ?? 0) - (int) ($account->d ?? 0));
        return self::lines([
            '✅ '.self::display((string) $gb)." گیگ ترافیک با موفقیت به اکانت زیر اضافه شد:\n",
            self::identity($account), '✅ ترافیک باقی‌مانده: <b>'.self::bytes($remaining).'</b>',
            $volume ? '📅 تاریخ انقضای جدید: <b>'.self::date($account->expired_at ?? null).'</b>' : '',
            $note ? "\n".e(trim($note)) : '',
        ]);
    }

    public static function inactiveProfile(): string
    {
        return "⚠️ پروفایل اتصال فعالی برای این اکانت وجود ندارد.\n\nلطفاً وضعیت اکانت خود را بررسی کنید.";
    }

    public static function profileError(bool $partner): string
    {
        $entry = $partner ? 'اطلاعات کاربر' : 'مشاهده اطلاعات کاربری';
        return "⚠️ ارسال اطلاعات اتصال کامل نشد.\n\nاطلاعات اتصال را از لینک اطلاعات اشتراک دریافت کنید یا از قسمت {$entry} مجدداً تلاش کنید.";
    }

    public static function activePlanName(object $account): string
    {
        $name = (string) ($account->account_plan_name ?? '');
        // Preserve unrelated and paid plan names, including historical purchases.
        return isset($account->id) && \App\Services\Growth\Gifts::isTrial($account)
            ? \App\Services\Growth\Gifts::PLAN_NAME : $name;
    }

    public static function planRow(string $label, string $title): string
    {
        $title = trim(preg_replace('/ \[#[0-9]+\]/u', '', $title));
        return in_array($title, ['', '-'], true) ? '' : $label.': <b>'.self::display($title).'</b>';
    }

    private static function renewed(string $heading, object $account, mixed $expiry, string $expiryLabel, string $title = ''): string
    {
        return self::lines([$heading."\n", self::identity($account),
            self::planRow('🧩 طرح فعال', self::activePlanName($account) ?: $title),
            $expiryLabel.': <b>'.self::date($expiry).'</b>',
            '🔒 محدودیت اتصال: <b>'.self::limit($account).'</b>']);
    }

    public static function lines(array $lines): string
    {
        return implode("\n", array_filter($lines, fn ($line) => $line !== ''));
    }

    private static function sections(array $sections): string
    {
        return implode(self::DIVIDER, array_filter($sections, fn ($section) => $section !== ''));
    }

    private static function subscription(string $type, string $url, array $connection): string
    {
        if ($url === '') {
            return '';
        }
        $title = $type === 'v2ray' ? '🔗 لینک اشتراک:' : '🔗 لینک اطلاعات اشتراک:';
        if ($type === 'smartdns' && !empty($connection['active']) && !empty($connection['registration_available'])) {
            $action = empty($connection['ip']) && empty($connection['ingress_ip']) ? 'ثبت IP فعلی' : 'به‌روزرسانی IP فعلی';
            $help = "\n\nلینک اشتراک را با اینترنت موردنظر در مرورگر باز کنید و «{$action}» را بزنید.";
        }
        return $title."\n\n<code>".e($url).'</code>'.($help ?? '');
    }

    private static function connection(object $account): array
    {
        return match (SubscriptionServiceType::of($account)) {
            'anyconnect' => self::anyConnect($account) ?? [],
            'ikev2', 'l2tp' => app(IpsecService::class)->credentials($account) ?? [],
            'smartdns' => app(SmartDnsService::class)->details($account) ?? [],
            default => [],
        };
    }

    private static function anyConnect(object $account): ?array
    {
        if (SubscriptionServiceType::of($account) !== 'anyconnect' || empty($account->anyconnect_instance_id)) {
            return null;
        }
        try {
            return app(AnyConnectService::class)->credentials($account);
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    private static function connectionRows(string $type, array $details, bool $information): string
    {
        if ($type === 'smartdns') {
            return self::lines([
                self::codeRow('🌐 DNS اصلی: ', $details['primary'] ?? null),
                self::codeRow('🌐 DNS پشتیبان: ', $details['secondary'] ?? null),
                $information ? (self::codeRow('📍 IP ثبت‌شده: ', $details['ip'] ?? $details['ingress_ip'] ?? null) ?: '📍 IP ثبت‌شده: ثبت نشده') : '',
            ]);
        }
        if (!in_array($type, ['anyconnect', 'ikev2', 'l2tp'], true)) {
            return '';
        }
        if (!$details) {
            return 'اطلاعات اتصال این اکانت در حال حاضر در دسترس نیست.';
        }
        if (!empty($details['countries'])) {
            $rows = [self::codeRow('👤 نام کاربری: ', $details['username']), self::codeRow('🔑 رمز عبور: ',$details['password'])];
            if (!empty($details['shared_psk'])) $rows[] = self::codeRow('🔐 Secret (L2TP): ', $details['shared_psk']);
            foreach ($details['countries'] as $endpoint) {
                $rows[] = self::codeRow(e($endpoint['name'])."\n",$endpoint['address']);
                if ($endpoint['username'] !== $details['username']) $rows[] = self::codeRow('👤 نام کاربری: ',$endpoint['username']);
                if (empty($details['shared_psk'])) $rows[] = self::codeRow('🔐 Secret (L2TP): ', $endpoint['psk'] ?? null);
                $rows[] = self::codeRow('🌐 Remote ID (IKEv2): ', $endpoint['remote_id'] ?? null);
            }
            return self::lines($rows);
        }
        return self::lines([
            $information ? self::codeRow('👤 نام کاربری: ', $details['username'] ?? null) : '',
            self::codeRow("🌐 آدرس سرور:\n", $details['address'] ?? null),
            self::codeRow('🔑 رمز عبور: ', $details['password'] ?? null),
            self::codeRow('🔐 Secret (L2TP): ', $details['psk'] ?? null),
            self::codeRow('🌐 Remote ID (IKEv2): ', $details['remote_id'] ?? null),
        ]);
    }

    private static function codeRow(string $label, ?string $value): string
    {
        return $value !== null && $value !== '' ? $label.'<code>'.e($value).'</code>' : '';
    }
}
