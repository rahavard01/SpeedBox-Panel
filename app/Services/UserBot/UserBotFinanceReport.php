<?php

namespace App\Services\UserBot;

use App\Models\UserBotOrder;
use App\Models\UserBotSession;
use App\Models\UserBotSetting;
use App\Services\AnyConnectService;
use App\Services\BotAccountMessages;
use App\Services\SubscriptionServiceType;
use App\Support\JalaliDateFormatter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class UserBotFinanceReport
{
    public const MENU = '📊 گزارش مالی ربات';
    public const CALLBACK = 'userbot_fin:';

    private const HOME = "👋 مدیر عزیز\n\nهر زمان رسید جدیدی ارسال شود، برای شما نمایش داده می‌شود";
    private const METRICS = [
        'buy_account' => '🛒 اکانت جدید',
        'renew_account' => '🔄 تمدید اکانت',
        'buy_traffic' => '➕ خرید ترافیک',
        'store' => '🛍 خرید محصول',
        'total' => '💰 جمع مبلغ فروش',
    ];

    public function handle(
        UserBotTelegram $bot,
        UserBotSetting $setting,
        string|int $chatId,
        string $action,
        ?string $callbackId,
        string|int|null $messageId,
    ): void {
        if ($callbackId) {
            $bot->answerCallbackQuery($callbackId);
        }

        if ($action === self::CALLBACK.'home') {
            if ($messageId) {
                $bot->deleteMessage($chatId, $messageId);
            }
            $bot->sendMessage($chatId, self::HOME, UserBotKeyboard::manager());
            return;
        }

        try {
            $view = $this->render((int) $setting->id, $action);
        } catch (Throwable $error) {
            report($error);
            $retry = $action === self::MENU ? 'summary:today' : substr($action, strlen(self::CALLBACK));
            $view = ["⚠️ <b>دریافت گزارش انجام نشد</b>\n\nلطفاً دوباره تلاش کنید.", [
                [$this->button('🔄 تلاش مجدد', $retry), $this->button('⬅️ بازگشت', 'home')],
            ]];
        }

        if ($view === null) {
            return;
        }

        [$text, $rows] = $view;
        // Keep neutral separators and mixed-script values in the same RTL text column.
        $rtl = "\u{200F}";
        $text = implode("\n", array_map(
            static fn (string $line) => $line === '' ? '' : $rtl.$line.$rtl,
            explode("\n", $text),
        ));
        $keyboard = ['inline_keyboard' => $rows];
        if ($messageId) {
            try {
                $bot->editMessageText($chatId, $messageId, $text, $keyboard);
            } catch (RequestException $error) {
                if ($error->response->status() !== 400
                    || !str_contains((string) $error->response->json('description'), 'message is not modified')) {
                    throw $error;
                }
            }
            return;
        }

        $bot->sendMessage($chatId, $text, $keyboard, protectContent: true);
    }

    public function render(int $settingId, string $action, ?CarbonImmutable $now = null): ?array
    {
        $periods = new UserBotFinancePeriods($now);
        if ($action === self::MENU) {
            return $this->summary($settingId, $periods->resolve('today'), $periods);
        }
        if (!preg_match('/^userbot_fin:(summary|orders|months|days)(?::([a-z0-9-]+))?(?::([1-9][0-9]{0,7}))?$/D', $action, $parts)) {
            return null;
        }

        $view = $parts[1];
        $id = $parts[2] ?? '';
        $page = (int) ($parts[3] ?? 1);
        if ($view === 'months' && $id === '') {
            return $this->trend($settingId, $periods->months());
        }
        if ($view === 'days' && ($days = $periods->days($id))) {
            return $this->trend($settingId, $days, $id, $page);
        }
        if (!in_array($view, ['summary', 'orders'], true) || !($range = $periods->resolve($id))) {
            return null;
        }

        return $view === 'orders' ? $this->orders($settingId, $range, $page) : $this->summary($settingId, $range, $periods);
    }

    private function query(int $settingId): Builder
    {
        return UserBotOrder::query()->where('setting_id', $settingId)->where('amount', '>', 0)
            ->whereIn('order_type', ['buy_account', 'renew_account', 'buy_traffic','store'])->where('status','!=','refunded');
    }

    private function inRange(int $settingId, array $range): Builder
    {
        return $this->query($settingId)
            ->where('payment_confirmed_at', '>=', $this->dbDate($range['from']))
            ->where('payment_confirmed_at', '<', $this->dbDate($range['to']));
    }

    private function dbDate(CarbonImmutable $date): string
    {
        return $date->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    private function totals(int $settingId, array $range): array
    {
        $rows = $this->inRange($settingId, $range)
            ->selectRaw('order_type, COUNT(*) AS order_count, SUM(amount) AS total_amount')
            ->groupBy('order_type')->get()->keyBy('order_type');
        return [
            'buy_account' => (int) ($rows['buy_account']->order_count ?? 0),
            'renew_account' => (int) ($rows['renew_account']->order_count ?? 0),
            'buy_traffic' => (int) ($rows['buy_traffic']->order_count ?? 0),
            ...isset($rows['store']) ? ['store'=>(int)$rows['store']->order_count] : [],
            'total' => (int) $rows->sum('total_amount'),
        ];
    }

    private function summary(int $settingId, array $range, UserBotFinancePeriods $periods): array
    {
        $id = $range['id'];
        $text = '<b>'.self::MENU.'</b>'."\n".e($range['label'])."\n\n".$this->row('📅 بازه گزارش', $range['description']);
        foreach ($this->totals($settingId, $range) as $metric => $value) {
            $text .= "\n".$this->row(self::METRICS[$metric], $this->value($metric, $value));
        }

        if (isset(UserBotFinancePeriods::QUICK[$id])) {
            // In Telegram iOS, long paired labels make the bubble wider than its RTL text column.
            return [$text, [
                [$this->button('امروز', 'summary:today'), $this->button('دیروز', 'summary:yesterday')],
                [$this->button('ماه جاری', 'summary:current'), $this->button('ماه قبل', 'summary:previous')],
                [$this->button('سفارش‌ها', 'orders:'.$id), $this->button('روند فروش', 'months')],
                [$this->button('🔄 به‌روزرسانی', 'summary:'.$id)],
                [$this->button('⬅️ بازگشت', 'home')],
            ]];
        }

        $rows = [[$this->button('🧾 سفارش‌ها', 'orders:'.$id)]];
        $back = 'months';
        if (strlen($id) === 7) {
            $rows[] = [$this->button('📅 روزهای این ماه', 'days:'.$id)];
        } else {
            $month = substr($id, 0, 7);
            $position = array_search($id, array_keys($periods->days($month)), true);
            $back = 'days:'.$month.':'.(intdiv((int) $position, 10) + 1);
        }
        $rows[] = [$this->button('🔄 به‌روزرسانی', 'summary:'.$id)];
        $rows[] = [$this->button('⬅️ بازگشت', $back)];

        return [$text, $rows];
    }

    private function trend(int $settingId, array $ranges, ?string $month = null, int $page = 1): array
    {
        $lastPage = $month ? (int) ceil(count($ranges) / 10) : 1;
        $page = min($page, $lastPage);
        $visible = $month ? array_slice($ranges, ($page - 1) * 10, 10, true) : $ranges;
        $chronological = array_reverse($visible, true);
        $first = reset($chronological);
        $last = end($chronological);

        // The date index bounds the scan. Buckets use the same exclusive boundaries as the reports.
        $case = 'CASE';
        $bindings = [];
        foreach ($chronological as $range) {
            $case .= ' WHEN payment_confirmed_at < ? THEN ?';
            $bindings[] = $this->dbDate($range['to']);
            $bindings[] = $range['id'];
        }
        $totals = $this->inRange($settingId, ['from' => $first['from'], 'to' => $last['to']])
            ->selectRaw($case.' END AS bucket, order_type, COUNT(*) AS order_count, SUM(amount) AS total_amount', $bindings)
            ->groupBy('bucket', 'order_type')->get()->groupBy('bucket');

        $title = $month ? '📊 <b>روند فروش روزانه</b>' : '📊 <b>روند فروش ماهانه</b>';
        $blocks = [];
        $buttons = [];
        foreach ($visible as $range) {
            $label = $range['label'];
            $heading = $label;
            if (!$range['to']->isStartOfDay()) {
                $heading .= $month
                    ? ' تا ساعت '.JalaliDateFormatter::persianDigits($range['to']->subSecond()->format('H:i'))
                    : ' تا امروز';
            }

            $rowsForRange = $totals->get($range['id'], collect())->keyBy('order_type');
            $lines = ['📅 <b>'.e($heading).'</b>'];
            foreach (self::METRICS as $metric => $metricLabel) {
                if ($metric==='store' && !isset($rowsForRange['store'])) continue;
                $value = $metric === 'total' ? $rowsForRange->sum('total_amount') : ($rowsForRange[$metric]->order_count ?? 0);
                $lines[] = $this->row($metricLabel, $this->value($metric, (int) $value));
            }
            $blocks[] = implode("\n", $lines);
            $buttonLabel = $month
                ? JalaliDateFormatter::forTelegram($range['from'], 'j')
                : explode(' ', $label, 2)[0];
            $buttons[] = $this->button($buttonLabel, 'summary:'.$range['id']);
        }
        $text = $title."\n\n".implode(BotAccountMessages::DIVIDER, $blocks);
        $rows = array_chunk($buttons, 2);
        if ($month) {
            $pager = $this->pagination('days:'.$month, $page, $lastPage);
            if ($pager) {
                $rows[] = $pager;
            }
            $text .= "\n".$this->row('📄 صفحه', $this->pageLabel($page, $lastPage));
        }
        $rows[] = [$this->button('⬅️ بازگشت', $month ? 'summary:'.$month : 'summary:today')];

        return [rtrim($text), $rows];
    }

    private function orders(int $settingId, array $range, int $page): array
    {
        $query = $this->inRange($settingId, $range);
        $lastPage = max(1, (int) ceil((clone $query)->count() / 3));
        $page = min($page, $lastPage);
        $orders = $query->orderByDesc('payment_confirmed_at')->orderByDesc('id')->forPage($page, 3)->get();

        $sessions = UserBotSession::query()->where('setting_id', $settingId)
            ->whereIn('id', $orders->pluck('session_id')->filter()->unique())
            ->get(['id', 'telegram_user_id', 'telegram_username'])->keyBy('id');
        $reservations = DB::table('speedbox_subscription_reservations')->whereIn('bot_order_id', $orders->modelKeys())
            ->orderBy('id')->pluck('state', 'bot_order_id');

        $text = "🧾 <b>سفارش‌ها</b>\n\n".$this->row('📅 بازه گزارش', $range['description'])
            ."\n".$this->row('📄 صفحه', $this->pageLabel($page, $lastPage));
        if ($orders->isEmpty()) {
            $text .= "\n\nهیچ سفارشی با پرداخت تأییدشده در این بازه وجود ندارد.";
        }
        foreach ($orders as $order) {
            $text .= BotAccountMessages::DIVIDER.$this->orderText($order, $sessions->get($order->session_id), $reservations->get($order->id));
        }

        $rows = [];
        $pager = $this->pagination('orders:'.$range['id'], $page, $lastPage);
        if ($pager) {
            $rows[] = $pager;
        }
        $rows[] = [$this->button('⬅️ بازگشت', 'summary:'.$range['id'])];
        return [$text, $rows];
    }

    private function orderText(UserBotOrder $order, ?UserBotSession $buyer, ?string $reservation): string
    {
        $payload = $order->payload ?? [];
        $selected = $payload['selected_plan'] ?? [];
        $snapshot = $payload['subscription_purchase_snapshot'] ?? [];
        // New purchases can retain the buyer's previously linked account until fulfillment.
        $email = $order->order_type === 'buy_account'
            ? ($payload['created_user']['email'] ?? $payload['subscription_result']['email'] ?? null)
            : ($order->account_email ?? $payload['subscription_result']['email'] ?? null);
        $account = $email ? DB::table('v2_user')->where('email', $email)->first() : null;
        $telegram = ltrim((string) ($payload['telegram_username'] ?? $buyer?->telegram_username), '@');
        $telegramId = $buyer?->telegram_user_id ?? $payload['telegram_chat_id'] ?? null;
        $type = match ($order->order_type) {
            'store' => 'خرید محصول',
            'buy_account' => 'خرید اکانت',
            'renew_account' => 'تمدید اکانت',
            'buy_traffic' => 'خرید ترافیک اضافه',
        };
        $status = match ($reservation) {
            'reserved' => 'رزرو شده',
            'activating' => 'در حال فعال‌سازی',
            'cancelled' => 'لغو شده',
            'activated' => 'انجام شده',
            default => match ($order->status) {
                'done' => empty($payload['reserved']) ? 'انجام شده' : 'رزرو شده',
                'failed', 'card_retry_pending', 'crypto_retry_pending' => 'نیاز به پیگیری',
                'rejected' => 'رد شده',
                default => $order->card_processing_error ? 'نیاز به پیگیری'
                    : ($order->order_type === 'buy_account' ? 'در انتظار ساخت' : 'در انتظار انجام'),
            },
        };
        $plan = $snapshot['title'] ?? trim(($selected['title'] ?? '').' '.($selected['group_name'] ?? ''));
        $service = $selected['service_type'] ?? $account?->service_type ?? $payload['created_user']['service_type'] ?? null;
        if (!$service && isset($snapshot['update']['plan_id'])) {
            $service = DB::table('v2_plan')->where('id', $snapshot['update']['plan_id'])->value('service_type');
        }
        $serviceName = $order->order_type==='store' ? 'فروشگاه' : ($service ? SubscriptionServiceType::label($service)
            : ($order->plan_key ? BotOrderMessages::selection($order->plan_key, $account, '—')['service'] : '—'));
        $accountName = match (true) {
            $account !== null => html_entity_decode(BotAccountMessages::username($account), ENT_QUOTES, 'UTF-8'),
            !empty($email) => AnyConnectService::displayUsername($email),
            default => '—',
        };
        $method = match ($order->payment_method) {
            'card' => 'کارت به کارت',
            'crypto' => 'ارز دیجیتال',
            default => '—',
        };

        return implode("\n", [
            $this->row('🧾 شماره سفارش', BotAccountMessages::display((string) ($order->order_code ?: $order->id)), escaped: true),
            $this->row('📦 نوع سفارش', $type),
            ...($order->order_type==='store' ? [] : [$this->row('👤 نام کاربری اکانت', Str::limit($accountName, 64), code: true)]),
            $this->row($order->order_type==='store'?'🛍 محصول':'🧩 طرح', Str::limit($plan ?: ($order->plan_key ?: '—'), 96)),
            BotAccountMessages::serviceRow($serviceName),
            $this->row('💰 مبلغ سفارش', BotAccountMessages::money($order->amount)),
            ...(isset($payload['offer_title']) && $payload['offer_title'] !== '' ? [$this->row('🏷 جشنواره', $payload['offer_title'])] : []),
            $this->row('💳 روش پرداخت', $method),
            $this->row('👤 کاربر تلگرام', $telegram !== '' ? '@'.Str::limit($telegram, 64)
                : ($telegramId ? 'شناسه '.JalaliDateFormatter::persianDigits((string) $telegramId) : '—')),
            $this->row('🕒 زمان تأیید پرداخت', JalaliDateFormatter::forTelegram($order->payment_confirmed_at, 'H:i Y/m/d')),
            $this->row('✅ وضعیت پرداخت', 'تأیید شده'),
            $this->row('📌 وضعیت سفارش', $status),
        ]);
    }

    private function pagination(string $action, int $page, int $last): array
    {
        $buttons = [];
        if ($page > 1) {
            $buttons[] = $this->button('⬅️ صفحه قبل', $action.':'.($page - 1));
        }
        if ($page < $last) {
            $buttons[] = $this->button('➡️ صفحه بعد', $action.':'.($page + 1));
        }
        return $buttons;
    }

    private function pageLabel(int $page, int $last): string
    {
        return JalaliDateFormatter::persianDigits("{$page} از {$last}");
    }

    private function value(string $metric, int $value): string
    {
        return $metric === 'total' ? BotAccountMessages::money($value) : JalaliDateFormatter::persianDigits((string) $value);
    }

    private function button(string $text, string $action): array
    {
        return ['text' => $text, 'callback_data' => self::CALLBACK.$action];
    }

    private function row(string $label, string $value, bool $code = false, bool $escaped = false): string
    {
        $tag = $code ? 'code' : 'b';
        return $label.': <'.$tag.'>'.($escaped ? $value : e($value)).'</'.$tag.'>';
    }
}
