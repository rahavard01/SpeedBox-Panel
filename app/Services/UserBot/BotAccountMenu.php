<?php

namespace App\Services\UserBot;

use App\Models\{UserBotSession, UserBotSetting};
use App\Services\BotAccountMessages as Messages;
use App\Services\SubscriptionReservationService;
use App\Services\UserBot\BotAccounts as A;
use Illuminate\Support\Collection;

final class BotAccountMenu
{
    private A $accounts;
    private string $chat;
    private const ACTIONS = [A::INFO, A::RENEW, A::TRAFFIC];
    private const NEXT = 'صفحه بعد ➡️';
    private const PREV = '⬅️ صفحه قبل';

    public function __construct(private UserBotTelegram $bot, private UserBotSetting $setting, private UserBotSession $session)
    {
        $this->accounts = new A($setting, $session);
        $this->chat = $session->telegram_chat_id;
    }

    private function ask(string $state, array $data, string $message, array $rows = []): bool
    {
        $this->session->update(['state' => $state, 'state_data' => $data]);
        if (!$rows || !in_array(BotUsername::CONFIRM, $rows[0], true)) $rows[] = [A::BACK];
        $this->bot->sendMessage($this->chat, $message, UserBotKeyboard::reply($rows));
        return true;
    }

    private function finish(string $text): bool
    {
        $this->session->update(['state' => null, 'state_data' => null, 'account_email' => null,
            'account_snapshot' => null, 'account_sub_link' => null]);
        $this->bot->sendMessage($this->chat, $text, $this->accounts->home());
        return true;
    }

    // Return false only when the existing webhook should continue with the resolved action.
    public function handle(string &$text): bool
    {
        $state = (string) $this->session->state;
        $data = $this->session->state_data ?: [];
        $back = in_array($text, [A::BACK, BotUsername::CANCEL], true);
        $action = $data['action'] ?? A::MINE;
        $confirm = [[BotUsername::CONFIRM, BotUsername::CANCEL]];
        $warn = preg_match('/^(🔄 تمدید همین اکانت|➕ خرید ترافیک همین اکانت) \((.+)\)$/u', $text, $matches);
        $managed = str_starts_with($state, 'accounts_');
        if ($state === 'waiting_login_link' && !$back) {
            $resolved = app(UserBotAccountResolver::class)->resolve($this->setting, $text);
            if (!$resolved || mb_strlen($text) > 1000) {
                return $this->ask($state, $data, "⛔️ دسترسی غیرمجاز\n\nلطفاً لینک صحیح اکانت خود را ارسال کنید.");
            }
            $link = $this->accounts->save((int) $resolved['snapshot']['id'], $text);
            $entry = $this->accounts->entries()->get($link->id);
            if (!$entry) return $this->finish('⚠️ اکانت در دسترس نیست.');
            if (in_array($action, self::ACTIONS, true)) return $this->dispatch($entry, $action, $text);
            if ($action === A::ADD) return $this->detail($entry, $link->wasRecentlyCreated ? '✅ اکانت اضافه شد.' : 'ℹ️ این اکانت قبلاً اضافه شده است.');
            return $this->finish("✅ ورود با موفقیت انجام شد\n\n".Messages::identity($entry->user));
        }
        if (!$managed && !$warn && !in_array($text, [...self::ACTIONS, A::MINE, A::ADD, '🔐 ورود', '🚪 خروج'], true)) return false;
        if ($text === '🔐 ورود' || $text === A::ADD) {
            return $this->ask('waiting_login_link', ['action' => $text], '🔐 لطفاً لینک اکانت خود را ارسال کنید');
        }
        $entries = $this->accounts->entries();
        if ($entries->isEmpty()) {
            $this->session->update(['is_logged_in' => false, 'account_email' => null, 'account_sub_link' => null, 'account_snapshot' => null]);
            return $this->ask('waiting_login_link', ['action' => $text], "🔐 لطفاً ابتدا به اکانت خود وارد شوید\n\nلینک اکانت خود را ارسال کنید");
        }
        if ($warn) {
            $action = str_starts_with($matches[1], '🔄') ? A::RENEW : A::TRAFFIC;
            $found = $entries->filter(fn ($e) => self::warningButton($e->user, $action) === $text);
            return $found->count() === 1 ? $this->dispatch($found->first(), $action, $text) : $this->listing($entries, $action);
        }
        if ($text === A::MINE || ($back && in_array($state, ['accounts_detail', 'accounts_all'], true))) {
            return $this->listing($entries, A::MINE, $data['page'] ?? 0);
        }
        if ($text === '🚪 خروج' || ($state === 'accounts_list' && $text === A::ALL && $action === A::MINE)) {
            return $this->ask('accounts_all', ['ids' => $entries->keys()->all()], 'آیا از خروج از همه اکانت‌ها اطمینان دارید؟', $confirm);
        }
        if ($state === 'accounts_all' && $text === BotUsername::CONFIRM) {
            $this->accounts->links()->whereIn('id', $data['ids'])->delete();
            return $this->finish('🚪 از همه اکانت‌ها خارج شدید.');
        }
        if ($state === 'accounts_list') {
            if ($back) return false;
            if (isset($data['buttons'][$text]) && ($entry = $entries->get($data['buttons'][$text]))) {
                return $action === A::MINE ? $this->detail($entry, '', $data['page']) : $this->dispatch($entry, $action, $text);
            }
            return $this->listing($entries, $action, $data['page'] + ($text === self::NEXT ? 1 : ($text === self::PREV ? -1 : 0)));
        }
        if (!$managed && in_array($text, self::ACTIONS, true)) {
            return $this->listing($entries, $text, 0, $text);
        }
        $entry = $entries->get($data['link'] ?? 0);
        if (!$entry) return $this->listing($entries, A::MINE);
        $link = $entry->link;
        $user = $entry->user;
        if ($back) return $this->detail($entry, '', $data['page'] ?? 0);
        if ($state === 'accounts_detail') {
            if (in_array($text, self::ACTIONS, true)) return $this->dispatch($entry, $text, $text);
            if ($text === A::ALIAS) {
                return $this->ask('accounts_alias', $data, "🏷 لطفاً نام نمایشی این اکانت را وارد کنید.\n\nاین نام فقط برای شما نمایش داده می‌شود و نام کاربری را تغییر نمی‌دهد.",
                    $link->alias ? [[A::CLEAR]] : []);
            }
            if ($text === A::REMOVE) {
                return $this->ask('accounts_remove', $data, Messages::identity($user)."\n\nآیا از خروج از این اکانت اطمینان دارید؟\nاکانت حذف نمی‌شود.", $confirm);
            }
            if ($text === BotUsername::EDIT) return $this->ask('accounts_name', $data, BotUsername::prompt($user));
        }
        if ($state === 'accounts_alias') {
            if ($text === '' || mb_strlen($text) > 30 || preg_match('/[\p{Cc}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', $text)) {
                return $this->ask($state, $data, '⚠️ نام نمایشی را در یک خط و حداکثر ۳۰ کاراکتر وارد کنید.');
            }
            $link->update(['alias' => $text === A::CLEAR ? null : $text]);
            return $this->detail($entry, $link->alias ? '✅ نام نمایشی ذخیره شد.' : '✅ نام نمایشی حذف شد.');
        }
        if ($state === 'accounts_remove' && $text === BotUsername::CONFIRM) {
            $link->delete();
            return $this->finish('🚪 از این اکانت خارج شدید.');
        }
        try {
            if ($state === 'accounts_name') {
                $data['before'] = $user->email;
                $data['email'] = BotUsername::propose($user, $text);
                return $this->ask('accounts_confirm', $data, BotUsername::confirmation($user, $data['email']), $confirm);
            }
            if ($state === 'accounts_confirm' && $text === BotUsername::CONFIRM) {
                return $this->finish(BotUsername::change($user->id, $data['before'], $data['email'], $this->setting, $link));
            }
        } catch (\DomainException $e) {
            return $this->ask('accounts_name', $data, '⚠️ '.e($e->getMessage()));
        }
        return $this->detail($entry);
    }

    private function dispatch(object $entry, string $action, string &$text): bool
    {
        if (!$this->accounts->allows($entry->user, $action)) return $this->detail($entry, '⚠️ این گزینه برای اکانت شما فعال نیست.');
        if (!$this->accounts->select($entry)) return $this->finish('⚠️ دوباره وارد اکانت شوید.');
        $text = $action;
        return false;
    }

    private function listing(Collection $entries, string $action, int $page = 0, ?string &$direct = null): bool
    {
        $entries = $entries->filter(fn ($e) => $this->accounts->allows($e->user, $action));
        if ($entries->isEmpty()) return $this->finish('⚠️ اکانت واجد شرایط برای این عملیات وجود ندارد.');
        if ($direct !== null && $entries->count() === 1) return $this->dispatch($entries->first(), $action, $direct);
        $page = min(max(0, $page), intdiv($entries->count() - 1, 5));
        $buttons = [];
        $rows = [];
        foreach ($entries->slice($page * 5, 5) as $id => $entry) {
            $label = A::label($entry);
            while (isset($buttons[$label])) $label .= ' ('.html_entity_decode(Messages::username($entry->user)).')';
            $buttons[$label] = $id;
            $rows[] = [$label];
        }
        $navigation = array_values(array_filter([$page ? self::PREV : '', ($page + 1) * 5 < $entries->count() ? self::NEXT : '']));
        if ($navigation) $rows[] = $navigation;
        if ($action === A::MINE) $rows = [...$rows, [A::ADD], [A::ALL]];
        $purpose = match ($action) {
            A::INFO => ' برای مشاهده اطلاعات کاربری', A::RENEW => ' برای تمدید', A::TRAFFIC => ' برای خرید ترافیک', default => '',
        };
        return $this->ask('accounts_list', compact('buttons', 'page', 'action'),
            '<b>'.$action."</b>\n\nلطفاً اکانت مورد نظر".$purpose.' را انتخاب کنید.', $rows);
    }

    private function detail(object $entry, string $notice = '', int $page = 0): bool
    {
        $user = $entry->user;
        $alias = $entry->link->alias;
        $reserve = app(SubscriptionReservationService::class)->current($user->id);
        $remaining = max(0, ($user->transfer_enable ?? 0) - ($user->u ?? 0) - ($user->d ?? 0));
        $traffic = ($user->service_type ?? '') === 'smartdns' ? 'نامحدود' : Messages::bytes($remaining);
        $text = Messages::lines([
            $notice ? $notice."\n" : '', Messages::identity($user),
            $alias ? '🏷 نام نمایشی: <b>'.e($alias).'</b>' : '',
            Messages::planRow('🧩 طرح فعال', Messages::activePlanName($user)),
            '📊 ترافیک باقی‌مانده: <b>'.$traffic.'</b>',
            '🕒 زمان باقی‌مانده: <b>'.app(UserBotAccountResolver::class)->formatRemainingTime($user->expired_at ?? null).'</b>',
            $reserve ? Messages::reservationRows($user, $reserve) : '',
        ]);
        $rows = [[A::INFO]];
        foreach ([A::RENEW, A::TRAFFIC] as $op) if ($this->accounts->allows($user, $op)) $rows[] = [$op];
        return $this->ask('accounts_detail', ['link' => $entry->link->id, 'page' => $page], $text,
            [...$rows, [A::ALIAS, BotUsername::EDIT], [A::REMOVE]]);
    }

    public static function warningButton(object $user, string $action): string
    {
        return ($action === A::RENEW ? '🔄 تمدید همین اکانت' : '➕ خرید ترافیک همین اکانت')
            .' ('.html_entity_decode(Messages::username($user)).')';
    }
}
