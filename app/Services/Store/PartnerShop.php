<?php

namespace App\Services\Store;

use App\Models\{PanelBotSession, User};
use App\Services\{BotAccountMessages, PartnerBotMenu};
use App\Services\UserBot\UserBotTelegram;
use App\Support\JalaliDateFormatter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Direct purchases in the authenticated panel bot, never a customer-bot checkout. */
final class PartnerShop
{
    public const MENU = '🛍 فروشگاه';
    private const UNAVAILABLE = '⚠️ این محصول در حال حاضر موجود نیست';
    private const HOME = '↩️ بازگشت به منو';
    private const NEXT = 'صفحه بعد ➡️';
    private const PREV = '⬅️ صفحه قبل';

    public static function visible(User $user): bool
    {
        return !$user->banned && in_array((int)$user->role,[1,2],true)
            && Store::directCatalog($user)->exists();
    }

    private static function keyboard(array $buttons = []): array
    {
        $buttons[] = self::HOME;
        return ['keyboard'=>array_map(fn($text)=>[['text'=>$text]],$buttons),'resize_keyboard'=>true,'one_time_keyboard'=>false,'is_persistent'=>true];
    }

    public static function quantity(string $text): ?int
    {
        $text = strtr(trim($text), array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'),str_split('01234567890123456789')));
        return preg_match('/^[1-9][0-9]?$/D',$text) && (int)$text<=Store::MAX_QUANTITY ? (int)$text : null;
    }

    public static function handle(PanelBotSession $session, User $user, string $text, int $message, UserBotTelegram $tg): void
    {
        $chat = (string)$session->chat_id;
        $state = $session->payload['shop'] ?? [];
        if (!$message || $message<=($state['message']??0)) return;
        if ((string)$user->telegram_user_id!==$chat || $session->panel_user_id!=(int)$user->id || !self::visible($user)) {
            $session->update(['payload'=>null]);
            $tg->sendMessage($chat,'محصولی برای خرید در دسترس نیست');
            return;
        }
        if ($text===self::MENU) $state=[];
        $item = $state['item'] ?? null;
        $category = $state['category'] ?? null;
        $page = $state['page'] ?? 0;
        $prompt = null;
        if ($item) {
            $qty = self::quantity($text);
            if (!$qty) {
                $tg->sendMessage($chat,'تعداد را از ۱ تا ۵۰ وارد کنید',self::keyboard());
                return;
            }
            try {
                // Consume this selection once, even if two quantity messages arrive together.
                $order = DB::transaction(function () use ($session,$user,$state,$qty,$item,$chat) {
                    $locked = PanelBotSession::lockForUpdate()->find($session->id);
                    if (!$locked || $locked->state!=='logged_in' || $locked->panel_user_id!=$user->id
                        || ($locked->payload['shop']['key']??null)!==$state['key']) return null;
                    $buyer = User::lockForUpdate()->find($user->id);
                    Store::check($buyer && (string)$buyer->telegram_user_id===$chat && !$buyer->banned
                        && (int)$buyer->role===$state['role'],'دسترسی تغییر کرده است. دوباره وارد شوید.');
                    $row = Store::directCatalog($buyer)->where('m.id',$item)->first();
                    Store::check($row && $row->revision==$state['revision'] && $row->cost==$state['cost'],
                        'محصول تغییر کرده است. دوباره انتخاب کنید.');
                    Store::check($row->stock>0,self::UNAVAILABLE);
                    $order = Store::reserve($buyer->id,$item,$qty,$state['cost'],'partner:'.$buyer->id.':'.$state['key'],viaTelegram:true);
                    $locked->update(['payload'=>null]);
                    return $order;
                },3);
            } catch (ValidationException $e) {
                $error = $e->validator->errors()->first();
                if ($error==='اعتبار شما کافی نیست') {
                    $error=BotAccountMessages::insufficientCredit(['total_price'=>$qty*$state['cost'],'balance_before'=>$user->fresh()->credit]);
                }
                $tg->sendMessage($chat,$error,self::keyboard());
                return;
            }
            if ($order) self::deliver($tg,$user,$order,$chat);
            return;
        }

        if ($text===self::NEXT) ++$page;
        elseif ($text===self::PREV) $page=max(0,$page-1);
        elseif (isset($state['choices'][$text])) {
            $choice = $state['choices'][$text];
            if ($category===null) { $category=$choice; $page=0; }
            else {
                $row = Store::directCatalog($user)->where('m.id',$choice)->where('p.category',$category)->first();
                if ($row && $row->stock>0) {
                    $state = ['category'=>$category,'page'=>$page,'item'=>(int)$row->id,'cost'=>(int)$row->cost,
                        'revision'=>$row->revision,'role'=>(int)$user->role,'key'=>(string)Str::uuid(),'message'=>$message];
                    $session->update(['payload'=>['shop'=>$state]]);
                    $prompt = '📦 <b>'.e($row->title).'</b>'.($row->description ? "\n".e($row->description) : '');
                    if ($row->kind==='support' && $user->role==2) $prompt.="\nتحویل از طریق تیکت پشتیبانی";
                    $tg->sendMessage($chat,$prompt."\n\nتعداد مورد نظر را وارد کنید",self::keyboard());
                    return;
                }
                $prompt=self::UNAVAILABLE;
            }
        }

        $rows=Store::directCatalog($user)->get();
        if ($category!==null && !$rows->contains('category',$category)) { $category=null; $page=0; }
        $choices=[];
        foreach ($rows as $row) {
            if ($category===null) $choices['▫️ '.$row->category]=$row->category;
            elseif ($category===$row->category) {
                $label='📦 '.$row->title.($row->stock?'':' (ناموجود)');
                if (isset($choices[$label])) $label.=' #'.$row->id;
                $choices[$label]=(int)$row->id;
            }
        }
        $pages=array_chunk($choices,8,true);
        $page=min($page,max(0,count($pages)-1));
        $choices=$pages[$page]??[];
        $buttons=array_keys($choices);
        if ($page) $buttons[]=self::PREV;
        if (isset($pages[$page+1])) $buttons[]=self::NEXT;
        $session->update(['payload'=>['shop'=>compact('choices','category','page','message')]]);
        $tg->sendMessage($chat,$prompt ?? ($category===null?'دسته‌بندی مورد نظر را انتخاب کنید':'محصول را انتخاب کنید'),self::keyboard($buttons));
    }

    private static function codeMessages(string $receipt, string $ref, array $units, string $guide): array
    {
        $messages = [];
        $prompt = "\n\n👇 برای مشاهده محصول روی قسمت زیر بزنید";
        $message = $receipt.$prompt;
        $continuation = "🧾 شماره سفارش <code>$ref</code>".$prompt;
        $length = static fn(string $s) => intdiv(strlen(mb_convert_encoding(
            html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-16LE', 'UTF-8'
        )), 2);

        $last = array_key_last($units);
        foreach ($units as $i=>$unit) {
            $code = "\n<tg-spoiler>".e($unit).'</tg-spoiler>';
            $tail = $i===$last && $i!==array_key_first($units) && $length($continuation.$code.$guide)<=4096 ? $guide : '';
            if ($length($message.$code.$tail)>4096) {
                $messages[] = $message;
                $message = $continuation;
            }
            $message .= $code;
        }
        if ($guide!=='' && $length($message.$guide)>4096) {
            $messages[] = $message;
            $message = "🧾 شماره سفارش <code>$ref</code>";
        }
        $messages[] = $message.$guide;
        return $messages;
    }

    private static function deliver(UserBotTelegram $tg, User $user, object $order, string $chat): void
    {
        $ref = 'SB-'.$order->id;
        $home = PartnerBotMenu::build(true,$user);
        $date = JalaliDateFormatter::forTelegram($order->created_at,'H:i Y/m/d');
        $receipt = "✅ خرید شما با موفقیت انجام شد\n\n🛍 <b>".e($order->title)."</b>"
            ."\n🧾 شماره سفارش <code>$ref</code>"
            ."\n📦 تعداد ".BotAccountMessages::display((string)$order->quantity)
            .($date!=='' ? "\n📅 تاریخ سفارش ".$date : '');
        $guide = $order->instructions ? "\n\n".e($order->instructions) : '';
        try {
            if ($order->kind==='support') {
                if ($order->ticket_id) $receipt.="\n\nبرای دریافت محصول، تیکت این سفارش را در پنل باز کنید";
                $tg->sendMessage($chat,$receipt.$guide,$home,true);
                return;
            }
            if ($order->kind==='file') {
                $tg->sendMessage($chat,$receipt.$guide,$home,true);
                $units = Store::contents($order->id,$user->id);
                foreach ($units as $i=>$unit) {
                    $tg->storeDocument($chat,$unit,$ref.' · '.($i+1).'/'.count($units));
                }
                return;
            }
            $units = Store::contents($order->id,$user->id);
            foreach (self::codeMessages($receipt,$ref,$units,$guide) as $i=>$message) {
                $tg->sendMessage($chat,$message,$i===0 ? $home : null,true);
            }
        } catch (\Throwable) {
            $tg->sendMessage($chat,"خرید $ref ثبت شده است. دوباره خرید نکنید. سفارش را در فروشگاه پنل باز کنید",$home);
        }
    }
}
