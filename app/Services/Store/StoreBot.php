<?php

namespace App\Services\Store;

use App\Models\{UserBotSession, UserBotSetting};
use App\Services\UserBot\{UserBotKeyboard, UserBotTelegram};
use Illuminate\Support\Facades\{DB, Schema};
use App\Services\BotAccountMessages;

final class StoreBot
{
    const MENU = '🛍 فروشگاه';
    const HISTORY = '📦 خریدهای من';
    const BACK = '⬅️ بازگشت';
    const NEXT = 'صفحه بعد ➡️';
    const PREV = '⬅️ صفحه قبل';
    private const LABELS = [
        'pending'=>'در انتظار پرداخت','receipt'=>'در انتظار تأیید رسید','rejected'=>'رسید رد شد','checkout'=>'در حال پرداخت','review'=>'در حال بررسی',
        'sent'=>'آماده دریافت','ready'=>'آماده دریافت','failed'=>'آماده دریافت','requested'=>'در انتظار تأیید ارسال','opened'=>'تحویل داده شد',
        'cancelled'=>'لغو شد','expired'=>'منقضی','refunded'=>'بازپرداخت شد','refunding'=>'در انتظار بازپرداخت',
    ];

    public function __construct(private UserBotTelegram $tg, private UserBotSetting $setting, private UserBotSession $session) {}

    public static function rows(UserBotSetting $bot,UserBotSession $session): array
    {
        if (!Schema::hasTable('store_channels')) return [];
        if ((!$bot->active_users_only || $session->is_logged_in) && Store::listing($bot)->isNotEmpty()) return [[self::MENU]];
        return Store::history($bot,$session->telegram_chat_id)->exists() ? [[self::MENU]] : [];
    }

    private static function keyboard(object $o): ?array
    {
        if ($o->kind==='support' && !$o->delivered_at && in_array($o->state,Store::OPEN,true)) {
            $username=self::seller($o)->support_username;
            return filled($username) ? UserBotKeyboard::support($username) : null;
        }
        if ($o->kind!=='file') return null;
        $button = match ($o->state) {
            'ready','sent','failed','requested','opened'=>['text'=>'📥 دریافت فایل','callback_data'=>'store:open:'.$o->id],
            default=>null,
        };
        return $button ? ['inline_keyboard'=>[[$button]]] : null;
    }

    private static function receipt(object $o, bool $announcement=false): string
    {
        $number = e($o->order_code ?: 'SB-'.$o->id);
        $date = \App\Support\JalaliDateFormatter::forTelegram($o->created_at,'H:i Y/m/d');
        $summary = "🛍 <b>".e($o->title)."</b>\n🧾 شماره سفارش <code>{$number}</code>"
            .($o->sale_amount ? "\nمبلغ خرید ".BotAccountMessages::money($o->sale_amount) : '')
            ."\n📅 تاریخ سفارش ".$date;
        if ($o->kind === 'support' && in_array($o->state, Store::OPEN, true)) {
            if (SupportDelivery::onHold($o)) {
                $status = $o->supply_state === 'requested' ? 'وضعیت سفارش شما در حال بررسی است' : 'در انتظار بازپرداخت وجه';
                return $summary."\n".$status;
            }
            $heading = $o->delivered_at ? '✅ سفارش شما تحویل داده شد' : '✅ پرداخت شما با موفقیت انجام شد';
            $status = $o->delivered_at ? 'تحویل داده شد' : 'در انتظار تحویل';
            $guide = $o->delivered_at ? '' : "\n\nبرای دریافت محصول، شماره سفارش را برای پشتیبانی بفرستید"
                .($o->instructions ? "\n\n".e($o->instructions) : '');
            return ($announcement ? $heading."\n\n".$summary : $summary."\nوضعیت سفارش: ".$status).$guide;
        }
        if ($announcement) return $summary;
        $status = $o->state === 'opened' && $o->kind === 'text' ? 'کد ارسال شد' : self::LABELS[$o->state];
        return $summary."\nوضعیت سفارش: ".$status;
    }

    public static function seller(object $o): UserBotSetting
    {
        $bot = UserBotSetting::find($o->setting_id);
        Store::check($bot && $bot->owner_id==$o->owner_id && $bot->bot_token && Store::botId($bot)===$o->bot_id,'ربات این سفارش در دسترس نیست.');
        return $bot;
    }

    private static function sendCode(UserBotTelegram $tg, UserBotSetting $bot, object $o, bool $purchase=false): void
    {
        // The Telegram spoiler is included in the message itself. Telegram does
        // not report a tap. Claim the unit before sending to exclude refunds.
        $code=Store::contents($o->id,$o->owner_id,$bot,$o->chat)[0];
        $prefix=$purchase ? "✅ خرید شما با موفقیت انجام شد\n\n" : '';
        $o->state='opened';
        $text=$prefix.self::receipt($o,true)."\n\n👇 برای مشاهده محصول روی قسمت زیر بزنید\n<tg-spoiler>".e($code).'</tg-spoiler>';
        if ($o->instructions) $text.="\n\n".e($o->instructions);
        $tg->sendMessage($o->chat,$text,null,true);
        DB::table('store_orders')->where('id',$o->id)->where('state','requested')->update([
            'state'=>'opened','sent_at'=>now(),'delivered_at'=>now(),'updated_at'=>now(),
        ]);
    }

    public static function notify(int $id): bool
    {
        $o = DB::table('store_orders')->find($id);
        if (!$o || !$o->setting_id) return false;
        if (in_array($o->state,['ready','failed'],true) && SupportDelivery::onHold($o)) return false;
        $completed=$o->kind==='support' && $o->state==='opened' && $o->delivered_at && !$o->notice_at;
        if (!$completed && !in_array($o->state,['ready','failed','review','refunded','requested'],true)) return false;
        try {
            $bot=self::seller($o);
            $tg = new UserBotTelegram($bot->bot_token);
            if ($o->kind==='text' && in_array($o->state,['ready','failed','requested'],true)) {
                self::sendCode($tg,$bot,$o,true);
                return true;
            }
            if ($o->state==='requested') return false;
            $title = match ($o->state) {
                'refunded'=>'✅ مبلغ سفارش بازگردانده شد',
                'review'=>'پرداخت ثبت شد، دوباره پرداخت نکنید',
                default=>"✅ خرید شما با موفقیت انجام شد\nبرای دریافت فایل، دکمه زیر را بزنید",
            };
            if ($o->kind==='support' && in_array($o->state,Store::OPEN,true)) {
                $tg->sendMessage($o->chat,self::receipt($o,true),self::keyboard($o),true);
            } else $tg->sendMessage($o->chat,$title."\n\n".self::receipt($o,true),self::keyboard($o),true);
            $ok = true;
        } catch (\Throwable) {
            $ok = false;
        }
        if ($completed) {
            DB::table('store_orders')->where('id',$id)->whereNull('notice_at')
                ->update([($ok?'notice_at':'failed_at')=>now(),'updated_at'=>now()]);
        }
        if (in_array($o->state,['ready','failed'],true)) {
            DB::table('store_orders')->where('id',$id)->whereIn('state',['ready','failed'])->update([
                'state'=>$ok?'sent':'failed',($ok?'sent_at':'failed_at')=>now(),'updated_at'=>now(),
            ]);
        }
        return $ok;
    }

    public static function sendApproved(\App\Models\UserBotOrder $payment): array
    {
        $o = DB::table('store_orders')->where('bot_order_id',$payment->id)->first();
        if (!$o || $o->setting_id!=$payment->setting_id) throw new \DomainException('سفارش یافت نشد.');
        if (!in_array($o->state,['ready','failed'],true) && !($o->kind==='text' && $o->state==='requested')) return ['status'=>'skipped'];
        if (SupportDelivery::onHold($o)) return ['status'=>'skipped'];
        if (!self::notify($o->id)) throw new \RuntimeException('ارسال رسید خرید تأیید نشد.');
        return ['status'=>'sent'];
    }

    public function resume(array $data): bool
    {
        $args=$data['store_path'] ?? [];
        if (!$args || ($this->setting->active_users_only && !$this->session->is_logged_in)) return false;
        if (!$this->back(['screen'=>'confirm','args'=>$args])) return false;
        return true;
    }

    private function navigate(string $screen, array $args=[], int $page=0): void
    {
        $chat = $this->session->telegram_chat_id;
        $data = compact('screen','args','page') + ['flat'=>true];
        $choices = [];
        $extras = [];
        if ($screen==='history') {
            $rows = Store::history($this->setting,$chat)->orderByDesc('id')->offset($page*8)->limit(9)->get();
            $message = $rows->isEmpty()?'هنوز خریدی ثبت نکرده‌اید':'📦 خریدهای من'."\n".'سفارش مورد نظر را انتخاب کنید';
            foreach ($rows->take(8) as $o) $choices['خرید '.$o->title.' - '.($o->order_code ?: "SB-{$o->id}")] = $o->id;
            if ($page) $extras[]=[self::PREV];
            if ($rows->count()>8) $extras[]=[self::NEXT];
        } else {
            $list = $this->setting->active_users_only && !$this->session->is_logged_in ? collect() : Store::listing($this->setting);
            $cats=$list->pluck('category')->unique();
            if ($screen==='categories') {
                $message = "🛍 فروشگاه".($cats->isEmpty()?'':"\nدسته‌بندی مورد نظر را انتخاب کنید");
                foreach ($cats as $category) $choices['▫️ '.$category]=$category;
                $extras[]=[self::HISTORY];
            } elseif ($screen==='products') {
                $products=$list->where('category',$args['category']);
                if ($products->isEmpty()) { $this->navigate('categories'); return; }
                $message = '<b>'.e($args['category'])."</b>\nمحصول را انتخاب کنید";
                foreach ($products as $r) {
                    $choices[$r->title.' - '.($r->stock?BotAccountMessages::money($r->price):'ناموجود')]=$r->id;
                }
            } else {
                $r = $list->firstWhere('id',$args['item']);
                if (!$r) { $this->navigate('categories'); return; }
                if ($r->stock) {
                    $this->session->update(['state'=>'buy_select_payment_method','state_data'=>[
                        'order_type'=>'store', 'traffic_gb'=>null, 'amount'=>(int)$r->price, 'store_path'=>$args,
                        'selected_plan'=>['model_id'=>$r->id,'cost'=>$r->cost,'bot_id'=>Store::botId($this->setting),
                            'plan_key'=>'store:'.$r->id, 'title'=>$r->title,'kind'=>$r->kind,
                            'description'=>$r->custom ?: $r->description],
                    ]]);
                    return;
                }
                $message = '<b>'.e($r->title)."</b>\nناموجود";
            }
        }
        if ($screen!=='history' && count($choices)>8) {
            $last = intdiv(count($choices)-1,8);
            $data['page'] = $page = min($last,max(0,$page));
            $choices = array_slice($choices,$page*8,8,true);
            $arrows = [];
            if ($page>0) $arrows[] = self::PREV;
            if ($page<$last) $arrows[] = self::NEXT;
            $extras = [$arrows,...$extras];
        }
        $this->session->update(['state'=>'store','state_data'=>$data+['choices'=>$choices]]);
        $keys = array_map(fn($s)=>[(string)$s],array_keys($choices));
        $this->tg->sendMessage($chat,$message,UserBotKeyboard::reply([...$keys,...$extras,[self::BACK]]));
    }

    private function back(array $data): bool
    {
        $a = $data['args'];
        $s=$data['screen'];
        if ($s==='confirm' && isset($a['category'])) $this->navigate('products',['category'=>$a['category']]);
        elseif (in_array($s,['products','history','confirm'],true)) $this->navigate('categories');
        else return false;
        return true;
    }

    public function handle(string $text, ?string $callback, int $message): bool
    {
        $chat = $this->session->telegram_chat_id;
        $in = $this->session->state==='store';
        $data = $in ? $this->session->state_data : [];
        $history = ($data['screen']??'')==='history';
        if (!$callback && $in && !$history && !isset($data['flat']) &&
            (!$this->setting->active_users_only || $this->session->is_logged_in) &&
            !in_array($text,['/start',self::BACK,self::HISTORY,'💬 پشتیبانی','/paysupport'],true)) {
            $this->navigate('categories'); return true;
        }
        if ($callback) {
            if (!preg_match('/^store:(open|hide):(\d+)$/D',$text,$m)) return false;
            $this->tg->answerCallbackQuery($callback);
            $o = Store::history($this->setting,$chat)->find((int)$m[2]);
            if (!$o) return true;
            if ($m[1]==='hide') {
                $this->tg->deleteMessage($chat,$message);
            } elseif ($o->kind==='support') {
                $this->tg->sendMessage($chat,self::receipt($o),self::keyboard($o),true);
            } elseif (in_array($o->state,Store::OPEN,true)) {
                try {
                    if ($o->kind!=='file') {
                        self::sendCode($this->tg,$this->setting,$o);
                        return true;
                    }
                    $payload=Store::contents($o->id,$o->owner_id,$this->setting,$chat)[0];
                    $number=$o->order_code ?: 'SB-'.$o->id;
                    $this->tg->storeDocument($chat,$payload,trim($number."\n".$o->instructions));
                } catch (\Throwable) {
                    $this->tg->sendMessage($chat,'ارسال محصول تأیید نشد، از «خریدهای من» دوباره اقدام کنید',self::keyboard($o));
                    return true;
                }
                DB::table('store_orders')->where('id',$o->id)->where('state','requested')
                    ->update(['state'=>'opened','delivered_at'=>now(),'updated_at'=>now()]);
            } else $this->tg->sendMessage($chat,self::receipt($o));
            return true;
        }
        if ($text==='/paysupport') {
            $this->tg->sendMessage($chat,'برای پیگیری پرداخت، شماره سفارش را به پشتیبانی بدهید و کد محصول را نفرستید'.
                ($this->setting->support_username?"\n@".e(ltrim($this->setting->support_username,'@')):''),UserBotKeyboard::reply([['💬 پشتیبانی'],[self::BACK]]));
            return true;
        }
        if ((!$in && !in_array($text,[self::MENU,self::HISTORY],true)) || in_array($text,['/start','💬 پشتیبانی'],true)) return false;
        if (!$in && $this->session->state && !in_array($this->session->state,['guest','user'])) return false;
        if ($text===self::HISTORY) { $this->navigate('history'); return true; }
        if ($in && ($history || !$this->setting->active_users_only || $this->session->is_logged_in)
            && in_array($data['screen'],['categories','products','history'],true)
            && in_array($text,[self::NEXT,self::PREV],true)) {
            $this->navigate($data['screen'],$data['args'],max(0,$data['page']+($text===self::NEXT?1:-1))); return true;
        }
        $value = $data['choices'][$text]??null;
        if ($history && $value) {
            $o = Store::history($this->setting,$chat)->find($value);
            if ($o && $o->kind==='text' && in_array($o->state,Store::OPEN,true)) {
                try {
                    self::sendCode($this->tg,$this->setting,$o);
                } catch (\Throwable) {
                    $this->tg->sendMessage($chat,'ارسال محصول تأیید نشد، دوباره سفارش مورد نظر را انتخاب کنید');
                }
            }
            elseif ($o) $this->tg->sendMessage($chat,self::receipt($o),self::keyboard($o),true);
            return true;
        }
        if ($text===self::BACK) return $this->back($data);
        if ($this->setting->active_users_only && !$this->session->is_logged_in) {
            if (!Store::history($this->setting,$chat)->exists()) return false;
            $this->navigate('categories'); return true;
        }
        if ($text===self::MENU || $value===null) { $this->navigate('categories'); return true; }
        $args = $data['args'];
        switch ($data['screen']) {
            case 'categories': $this->navigate('products',['category'=>$value]); break;
            case 'products': $this->navigate('confirm',$args+['item'=>$value]); break;
            case 'confirm': $this->navigate('categories'); break;
        }
        return true;
    }
}
