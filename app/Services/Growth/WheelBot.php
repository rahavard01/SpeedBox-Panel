<?php

namespace App\Services\Growth;

use App\Models\{UserBotSession, UserBotSetting};
use App\Services\{BotAccountMessages as Message, SubscriptionServiceType};
use App\Services\UserBot\{BotAccounts, UserBotKeyboard, UserBotTelegram};
use App\Utils\Helper;
use Illuminate\Support\Facades\{Cache, Log, Schema};

final class WheelBot
{
    public const MENU='🎡 '.WheelRules::TITLE;
    public const HISTORY='🎁 جوایز من';

    public function __construct(private UserBotTelegram $api, private UserBotSetting $bot, private UserBotSession $s) {}

    public static function rows(UserBotSetting $bot, UserBotSession $s): array
    {
        if (!Schema::hasTable(WheelRules::TABLE) || !$s->telegram_user_id || $s->telegram_user_id==$bot->owner_telegram_chat_id
            || $s->telegram_chat_id!=$s->telegram_user_id || $s->state==='manager') return [];
        if ($s->is_logged_in && Wheel::live($bot) && Wheel::targets($bot,$s)->isNotEmpty()) return [[self::MENU]];
        return Wheel::history($bot,$s)->where('kind','traffic')->whereNull('account_id')->exists() ? [[self::HISTORY]] : [];
    }

    private function send(string $text, array $rows=[]): void
    {
        $buttons=array_map(fn($r)=>[['text'=>$r[0],'callback_data'=>'wheel:'.$r[1]]],$rows);
        $this->api->sendMessage($this->s->telegram_chat_id,$text,$buttons?['inline_keyboard'=>$buttons]:null);
    }

    public static function next(?object $event,bool $countdown=false): string
    {
        $now=Wheel::today();
        $midnight=$now->addDay()->startOfDay()->timestamp;
        if (!$event || !$event->active || $event->ends<=$midnight) return '';
        if (!$countdown) return "\n\n🍀 فردا دوباره شانست رو امتحان کن";
        $minutes=(int)ceil(($midnight-$now->timestamp)/60);
        return "\n\n🕐 تا فرصت بعدی ".Message::display(sprintf('%02d ساعت و %02d دقیقه',intdiv($minutes,60),$minutes%60));
    }

    private function menu(): void
    {
        $event=Wheel::live($this->bot);
        $links=[[self::HISTORY,'history:0'],[BotAccounts::BACK,'home']];
        if (!$event) {
            $this->send(Wheel::INACTIVE,$links);
            return;
        }
        $today=Wheel::today()->toDateString();
        if (Wheel::history($this->bot,$this->s)->where('play_day',$today)->exists()) {
            $this->send('⏳ <b>از شانس امروزت استفاده کردی</b>'.self::next($event,true),$links);
            return;
        }
        if (!$this->s->is_logged_in || Wheel::targets($this->bot,$this->s)->isEmpty()) {
            $this->send(Wheel::NO_ACCOUNT,$links);
            return;
        }
        $this->send("🎡 <b>گردونه شانس</b>\n\nگردونه رو بچرخون و شانست رو برای دریافت جایزه امتحان کن\n\n🍀 شانس باقی‌مانده امروز: ۱",
            [['🎡 چرخاندن گردونه',"spin:$event->id:$today"],...$links]);
    }

    private function history(int $page): void
    {
        $items=Wheel::history($this->bot,$this->s)->where('kind','!=','empty')
            ->orderByRaw('case when account_id is null then 0 else 1 end')->orderByDesc('id')->offset($page*8)->limit(9)->get();
        $rows=[];
        foreach ($items->take(8) as $spin) {
            $status=$spin->account_id?'✅':'⏳';
            $label=$spin->kind==='account'?'اکانت هدیه':Message::display($spin->prize);
            $rows[]=[$status.' '.$label.' · '.Message::date(strtotime($spin->created_at)),'show:'.$spin->id];
        }
        $text="🎁 <b>جوایز من</b>\n\n".($rows?'برای مشاهده یا دریافت جایزه، آن را انتخاب کنید':'هنوز جایزه‌ای دریافت نکرده‌اید');
        if ($items->count()>8) $rows[]=['صفحه بعد','history:'.($page+1)];
        if ($page) $rows[]=['صفحه قبل','history:'.($page-1)];
        $rows[]=[BotAccounts::BACK,Wheel::live($this->bot)?'menu':'home'];
        $this->send($text,$rows);
    }

    private function result(object $spin, bool $new, bool $claimed=false): void
    {
        $event=$new ? Wheel::live($this->bot) : null;
        if ($event && $event->id!=$spin->campaign_id) $event=null;
        $tail=self::next($event);
        $back=($new || $claimed)?[self::HISTORY,'history:0']:[BotAccounts::BACK,'history:0'];
        $title=$new?"🎉 <b>تبریک! برنده شدید</b>\n\n":'';
        if ($spin->kind==='empty') {
            $this->send("🍀 <b>این بار برنده نشدی</b>\n\nامیدواریم دفعه بعد شانس با تو باشه".$tail,[$back]);
            return;
        }
        $prize='🎁 '.Message::display($spin->prize).' ترافیک';
        if (!$spin->account_id) {
            $choices=[];
            foreach (Wheel::targets($this->bot,$this->s,$spin) as $id=>$entry) {
                $choices[]=[BotAccounts::label($entry).' · '.SubscriptionServiceType::label($entry->user->service_type??'v2ray'),"claim:$spin->id:$id"];
            }
            $hint=$choices?'اکانت موردنظر برای دریافت جایزه را انتخاب کنید':'جایزه شما محفوظ است، پس از فعال شدن اکانت مجاز دوباره مراجعه کنید';
            $this->send($title.$prize."\n\n".$hint,[...$choices,$back]);
            return;
        }
        $entry=(new BotAccounts($this->bot,$this->s))->entries()->first(fn($e)=>$e->user->id==$spin->account_id);
        if (!$entry) {
            $this->send('✅ '.Message::display($spin->prize)."\n\nجایزه تحویل شده است، اکانت دیگر در فهرست شما نیست",[$back]);
            return;
        }
        $u=$entry->user;
        if ($spin->kind==='account') {
            if ($new) $this->send($title.'🎁 شما برنده یک اکانت رایگان شدید');
            $url=Helper::getSubscribeUrl($u->token);
            $this->api->sendPurchasedAccount($this->s->telegram_chat_id,$u,$url,Message::created($u,$url),UserBotKeyboard::forSession($this->s,$this->bot));
            return;
        }
        $receipt=$title.$prize."\n\n".Message::userRow($u)."\n✅ ترافیک با موفقیت به اکانت شما اضافه شد".$tail;
        if ($claimed && !Wheel::live($this->bot) && !self::rows($this->bot,$this->s)) {
            $this->api->sendMessage($this->s->telegram_chat_id,$receipt,UserBotKeyboard::forSession($this->s,$this->bot));
            return;
        }
        $this->send($receipt,[$back]);
    }

    public function handle(string $text,?string $callback,int $prompt=0): void
    {
        if ($callback) {
            try { $this->api->answerCallbackQuery($callback); } catch (\Throwable) {}
        }
        if (!Schema::hasTable(WheelRules::TABLE)) {
            $this->send(Wheel::INACTIVE);
            return;
        }
        try {
            $history=Wheel::history($this->bot,$this->s);
            if ($text===self::HISTORY || preg_match('/^wheel:history:(\d{1,6})$/D',$text,$m)) {
                $this->history((int)($m[1]??0));
            } elseif (preg_match('/^wheel:spin:(\d+):(\d{4}-\d{2}-\d{2})$/D',$text,$m)) {
                if ($history->where('play_day',Wheel::today()->toDateString())->exists()) {
                    $this->menu();
                    $this->api->dismissGrowthPrompt($this->s->telegram_chat_id,$prompt);
                    return;
                }
                $spin=Wheel::play($this->bot,$this->s,(int)$m[1],$m[2]);
                $this->api->dismissGrowthPrompt($this->s->telegram_chat_id,$prompt);
                $prompt=0;
                try { $this->api->wheelAnimation($this->s->telegram_chat_id); } catch (\Throwable) {}
                $this->result($spin,true);
            } elseif (preg_match('/^wheel:claim:(\d+):(\d+)$/D',$text,$m)) {
                $this->result(Wheel::claim($this->bot,$this->s,(int)$m[1],(int)$m[2]),false,true);
            } elseif (preg_match('/^wheel:show:(\d+)$/D',$text,$m)) {
                $spin=$history->where('kind','!=','empty')->find($m[1]);
                Campaigns::require((bool)$spin,'جایزه در دسترس نیست');
                $this->result($spin,false);
            } elseif ($text==='wheel:home') {
                $this->api->sendMessage($this->s->telegram_chat_id,'منوی اصلی',UserBotKeyboard::forSession($this->s,$this->bot));
            } else {
                $this->menu();
            }
            if ($callback && $prompt) $this->api->dismissGrowthPrompt($this->s->telegram_chat_id,$prompt);
        } catch (\DomainException $e) {
            $low=$e->getMessage()===Wheel::LOW;
            $message=$e->getMessage();
            if (str_contains($message,'تعرفه') || str_contains($message,'مقدار ترافیک') || str_contains($message,'احتمال')) {
                $message='گردونه موقتاً در دسترس نیست، شانس امروز شما محفوظ است';
            }
            $this->send($low?'گردونه موقتاً در دسترس نیست، شانس امروز شما محفوظ است':e($message),[[BotAccounts::BACK,'menu']]);
            if ($low && $this->bot->owner_telegram_chat_id && Cache::add('wheel:low:'.$this->bot->id,true,3600)) {
                $this->api->sendMessage($this->bot->owner_telegram_chat_id,'⚠️ اعتبار پنل برای پوشش جوایز گردونه شانس کافی نیست، لطفاً کیف پول را شارژ کنید');
            }
        } catch (\Throwable $e) {
            Log::warning('growth.wheel',['setting'=>$this->bot->id,'error'=>$e::class]);
            $this->send('ارسال نتیجه انجام نشد، بخش جوایز من را بررسی کنید',[[self::HISTORY,'history:0'],[BotAccounts::BACK,'menu']]);
        }
    }
}
