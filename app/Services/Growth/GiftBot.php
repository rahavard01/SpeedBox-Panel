<?php

namespace App\Services\Growth;

use App\Models\{UserBotSession,UserBotSetting};
use App\Services\{BotAccountMessages as Message,SubscriptionServiceType};
use App\Services\UserBot\{UserBotTelegram,UserBotKeyboard,BotAccounts};
use Illuminate\Support\Facades\{DB,Log,RateLimiter};

final class GiftBot
{
    const MENU='🎁 '.Gifts::PLAN_NAME;
    const HISTORY='📊 دعوت‌های من';

    public static function buttons(array $rows): array
    {
        return ['inline_keyboard'=>array_map(fn($row)=>[['text'=>$row[0],'callback_data'=>'gift:'.$row[1]]],$rows)];
    }

    private function describe(array $r): string
    {
        $dns=$r['service']==='smartdns';
        $volume=$dns?'نامحدود':Message::bytes($r['mb']*1048576);
        return Message::serviceRow(SubscriptionServiceType::label($r['service']))
            ."\n📦 حجم هدیه: <b>$volume</b>\n⏳ اعتبار هدیه: <b>".Message::display((string)$r['hours'])." ساعت از فعال‌سازی</b>";
    }

    private function terms(array $r): string
    {
        $hours=Message::display((string)$r['link_hours']);
        $min=$r['minimum']?"\n\nحداقل حجم خرید برای سرویس‌های ترافیکی: <b>".Message::display((string)$r['minimum'])." گیگابایت</b>":'';
        return "<b>فعال‌سازی هدیه</b>\nدوستتان تا $hours ساعت بعد از ساخت لینک فرصت دارد هدیه را فعال کند. هر لینک فقط یک بار و برای کاربر جدید قابل استفاده است."
            ."\n\n<b>پاداش معرفی شما</b>\nاگر دوستتان در اولین سفارش پس از فعال‌سازی هدیه، اکانت جدید بخرد یا همان اکانت هدیه را تمدید کند، پس از تأیید سفارش پاداش می‌گیرید."
            ."\n\nبرای طرح رزرو، پاداش پس از فعال‌سازی طرح ثبت می‌شود."
            ."\n\nاین پاداش به اکانت شما اضافه خواهد شد. اگر چند اکانت داخل ربات داشته باشید، خودتان انتخاب می‌کنید پاداش روی کدام اکانت اضافه شود.".$min;
    }

    private static function waiting(string $reason,bool $short=false): string
    {
        [$label,$detail]=match ($reason) {
            'reservation'=>['پاداش در انتظار فعال‌سازی طرح رزرو شما','پس از فعال شدن طرح رزرو شما، پاداش قابل دریافت خواهد بود.'],
            'reset'=>['پاداش در انتظار بازنشانی حجم اکانت شما','پس از بازنشانی حجم اکانت شما، پاداش قابل دریافت خواهد بود.'],
            'order'=>['پاداش در انتظار تعیین تکلیف سفارش شما','پس از تعیین تکلیف سفارش شما، امکان دریافت پاداش دوباره بررسی می‌شود.'],
            'temporary'=>['پاداش شما در انتظار بررسی مجدد','امکان دریافت پاداش برای اکانت‌های شما دوباره بررسی می‌شود.'],
            default=>['پاداش در انتظار فعال‌سازی اکانت شما','پس از فعال شدن اکانت شما، پاداش قابل دریافت خواهد بود.'],
        };
        return $short?$label:$detail;
    }

    private static function reward(array $r): string
    {
        return Message::display((string)$r['reward']).($r['service']==='smartdns'?' روز':' گیگابایت');
    }

    public static function notification(object $g): array
    {
        $snap=json_decode($g->snapshot,true);
        $r=$snap['rules'];
        $referral=!empty($g->referral_entry_id);
        $confirmed=$referral && $r['criterion']==='join' ? 'عضویت دوستتان در کانال تأیید شد.' : 'خرید دوستتان تأیید شد.';
        $history=[self::HISTORY,'history'];
        if ($g->state==='claimed') {
            $u=DB::table('v2_user')->find($g->claimed_on);
            $field=$r['service']==='smartdns'?'اعتبار':'حجم';
            $text="🎉 <b>پاداش معرفی دریافت کردید!</b>\n\n✅ ".self::reward($r)." به $field اکانت شما اضافه شد.";
            if ($referral) $text="🎉 <b>دعوت موفق</b>\n\n".$confirmed."\n🎁 ".self::reward($r)." به $field اکانت شما اضافه شد.";
            if ($u && DB::table('user_bot_accounts')->where(['session_id'=>$g->sender,'user_id'=>$u->id])->exists()) {
                $text.="\n".Message::userRow($u);
            }
            if ($referral) {
                $paid=DB::table('growth_gifts')->where(['campaign_id'=>$g->campaign_id,'sender'=>$g->sender,'state'=>'claimed'])->count();
                $score=DB::table('growth_contest_entries')->where(['campaign_id'=>$g->campaign_id,'sender'=>$snap['sender']])->whereNotNull('verified_at')->count();
                $text.="\n\n✅ دعوت‌های موفق: ".Message::display($score)."\n🎁 مجموع پاداش‌های دریافتی: ".self::reward(['reward'=>$paid*$r['reward']]+$r);
            }
            return [$text."\n".Message::serviceRow(SubscriptionServiceType::label($r['service'])),[]];
        }
        if (!empty($snap['awaiting_account'])) {
            return ["⏳ <b>پاداش معرفی شما ثبت شد</b>\n\n$confirmed\n\n".self::waiting($snap['waiting_reason']??'account'),[$history]];
        }
        return ["🎉 <b>پاداش معرفی آمادهٔ دریافت است</b>\n\n$confirmed اکانتی را که می‌خواهید پاداش به آن اضافه شود انتخاب کنید.",
            [['🎁 دریافت پاداش','pick:'.$g->id]]];
    }

    private function sendLink(UserBotTelegram $api,UserBotSetting $b,UserBotSession $s,object $gift): void
    {
        $url=Gifts::existingUrl($b,$s,$gift);
        $hours=Message::display((string)json_decode($gift->snapshot,true)['rules']['link_hours']);
        $keyboard=self::buttons([[self::HISTORY,"history:0:link:$gift->id"],[BotAccounts::BACK,'new:'.$gift->campaign_id]]);
        array_unshift($keyboard['inline_keyboard'],[['text'=>'🎁 ارسال لینک دعوت','url'=>'https://t.me/share/url?url='.rawurlencode($url)]]);
        $api->sendMessage($s->telegram_chat_id,"🎁 <b>لینک دعوت آماده است</b>\n\nدوستتان تا $hours ساعت بعد از ساخت این لینک فرصت دارد هدیه را فعال کند. هر لینک فقط یک بار قابل استفاده است.\n\n<code>$url</code>",$keyboard);
    }

    // Keep the originating screen and page in the button, independent of other open messages.
    private static function origin(array $parts,int $offset): string
    {
        $action=$parts[$offset]??'home';
        $id=(int)($parts[$offset+1]??0);
        if ($id>0 && in_array($action,['show','link'],true)) return "$action:$id";
        return $action==='menu'?'menu':'home';
    }

    private function history(UserBotSetting $b,UserBotSession $s,int $page,string $origin): array
    {
        $labels=['issued'=>'منتظر فعال‌سازی هدیه','expired'=>'مهلت فعال‌سازی تمام شد','trial'=>'هدیه فعال شد','closed'=>'مهلت خرید تمام شد',
            'pending'=>'خرید در حال بررسی','ready'=>'پاداش آمادهٔ دریافت','claimed'=>'پاداش اضافه شد','lapsed'=>'مهلت دریافت پاداش تمام شد',
            'void'=>'دعوت لغو شد','excluded'=>'خرید مشمول پاداش نبود'];
        $list=Gifts::history($s)->latest('id')->skip(8*$page)->take(9)->get();
        $msg="📊 <b>دعوت‌های من</b>".Message::DIVIDER;
        $rows=[];
        $availability=[];
        foreach ($list->take(8) as $g) {
            $label=!empty($g->referral_entry_id) && $g->state==='pending' ? 'در انتظار واریز پاداش' : $labels[$g->state];
            if ($g->state==='ready') {
                if ($g->claim_by!==null && $g->claim_by<=time()) {
                    $label=$labels['lapsed'];
                } else {
                    $service=json_decode($g->snapshot,true)['rules']['service'];
                    $availability[$service]??=GiftSettlement::destinations($b,$s,$service);
                    [, $reason]=$availability[$service];
                    if ($reason) $label=self::waiting($reason,true);
                    else $rows[]=['🎁 دریافت پاداش '.Message::display((string)$g->id),"pick:$g->id:$page:$origin"];
                }
            }
            $msg.='🎁 دعوت '.Message::display((string)$g->id).' — '.$label."\n";
        }
        if ($page) $rows[]=['صفحه قبل','history:'.($page-1).':'.$origin];
        if ($list->count()>8) $rows[]=['صفحه بعد','history:'.($page+1).':'.$origin];
        return [$msg.($list->isEmpty()?'هنوز دعوتی ثبت نشده است.':''),[...$rows,[BotAccounts::BACK,$origin]]];
    }

    public function handle(UserBotTelegram $api,UserBotSetting $b,UserBotSession $s,string $text,?string $callback,int $prompt=0): void
    {
        $chat=$s->telegram_chat_id;
        if ($callback) {
            try { $api->answerCallbackQuery($callback); } catch (\Throwable) {}
        }
        $send=fn(string $msg,array $buttons=[])=>$api->sendMessage($chat,$msg,$buttons?self::buttons($buttons):null);
        $back=[BotAccounts::BACK,'home'];
        try {
            Campaigns::require(!RateLimiter::tooManyAttempts('growth:'.$s->id,30),'لطفاً کمی بعد دوباره تلاش کنید.');
            RateLimiter::hit('growth:'.$s->id,60);
            Campaigns::require($chat!=$b->owner_telegram_chat_id && $s->state!=='manager');
            $gifts=app(Gifts::class);
            $parts=$callback?explode(':',$text):[];
            $action=$parts[1]??($text===self::HISTORY?'history':'menu');
            $id=(int)($parts[2]??0);
            $account=(int)($parts[3]??0);
            if ($action==='preview') $text='/start g_'.($parts[2]??'');
            if (preg_match('/^\/start g_([a-f0-9]{40})$/D',$text,$m)) {
                $gift=$gifts->find($b,$m[1]);
                Campaigns::require($gift->sender_key!==Gifts::key($s),'استفاده از هدیه خودتان امکان‌پذیر نیست.');
                Campaigns::require(($gift->state==='issued' && $gift->expires>time()) || $gift->recipient==$s->id,'این هدیه مصرف شده یا مهلت آن تمام شده است.');
                $snapshot=json_decode($gift->snapshot,true);
                $r=$snapshot['rules'];
                $send("🎁 <b>یک هدیه برای شما داریم!</b>\n\n".$this->describe($r),
                    [['🎁 فعال‌سازی هدیه','use:'.$m[1]],$back]);
                return;
            }
            if ($action==='use' && preg_match('/^[a-f0-9]{40}$/D',$parts[2]??'')) {
                $back=[BotAccounts::BACK,'preview:'.$parts[2]];
                $u=$gifts->activate($b,$s,$parts[2]);
                $url=($s->account_snapshot['id']??null)==$u->id && $s->account_sub_link
                    ? $s->account_sub_link : \App\Utils\Helper::getSubscribeUrl($u->token);
                $api->sendAccount($chat,$u,$url,Message::created($u,$url,true),UserBotKeyboard::forSession($s,$b));
                return;
            }
            if ($action==='claim') {
                $back=[BotAccounts::BACK,'pick:'.$id];
                $settlement=app(GiftSettlement::class);
                $claimed=$settlement->claim($b,$s,$id,$account);
                $settlement->notify($claimed,$api);
                return;
            }
            if ($action==='history') {
                $send(...$this->history($b,$s,max(0,min(10000,$id)),self::origin($parts,3)));
                return;
            }
            if ($action==='link') {
                $gift=Gifts::history($s)->find($id);
                Campaigns::require((bool)$gift);
                $this->sendLink($api,$b,$s,$gift);
                return;
            }
            if ($action==='pick') {
                $back=[BotAccounts::BACK,'history:'.max(0,min(10000,$account)).':'.self::origin($parts,4)];
                $g=Gifts::history($s)->where('state','ready')->find($id);
                Campaigns::require($g && ($g->claim_by===null || $g->claim_by>time()),'این پاداش قابل دریافت نیست.');
                $r=json_decode($g->snapshot,true)['rules'];
                [$targets,$reason]=GiftSettlement::destinations($b,$s,$r['service']);
                $rows=$targets->map(function($e)use($id) {
                    $label=BotAccounts::label($e);
                    if ($e->link->alias) $label.=' ('.html_entity_decode(Message::username($e->user)).')';
                    return [$label,"claim:$id:".$e->user->id];
                })->values()->all();
                $msg="🏆 <b>انتخاب اکانت دریافت پاداش</b>\n\n".Message::serviceRow(SubscriptionServiceType::label($r['service']))
                    ."\n🎁 پاداش: ".self::reward($r);
                if ($g->claim_by!==null) $msg.="\n📅 مهلت دریافت: ".Message::date($g->claim_by);
                $send($msg."\n\n".($rows?'اکانت موردنظر را انتخاب کنید.':self::waiting($reason)),[...$rows,$back]);
                return;
            }
            $campaigns=Campaigns::live($b);
            if ($action==='menu' && $campaigns->count()!==1) {
                $rows=$campaigns->map(fn($c)=>['🎁 '.$c->title.' (تا '.Message::date($c->ends).')','show:'.$c->id])->values()->all();
                $msg=$rows?'رویداد موردنظر را انتخاب کنید.':'در حال حاضر رویداد فعالی وجود ندارد.';
                if ($rows || Gifts::history($s)->exists()) $rows[]=[self::HISTORY,$rows?'history:0:menu':'history'];
                $send($msg,[...$rows,$back]);
                return;
            }
            $c=$action==='menu'?$campaigns->first():$campaigns->firstWhere('id',$id);
            Campaigns::require((bool)$c);
            $id=$c->id;
            $r=Campaigns::giftRules(Campaigns::rules($c),Campaigns::costs());
            unset($r['days'],$r['hold']);
            $back=[BotAccounts::BACK,'show:'.$id];
            if ($action==='terms') {
                $send("📜 <b>شرایط رویداد</b>\n\n".$this->terms($r),[$back]);
                return;
            }
            if ($action==='issue') {
                $back=[BotAccounts::BACK,'new:'.$id];
                $source=$parts[3]??'';
                $gifts->issue($b,$s,$id,ctype_digit($source)?$account:$source,$callback);
                $gift=Gifts::history($s)->where('request_hash',Gifts::requestHash($s,$callback))->first();
                Campaigns::require((bool)$gift);
                $this->sendLink($api,$b,$s,$gift);
                return;
            }
            $plans=Campaigns::plans([],$b);
            $sources=Gifts::sources($b,$s,$plans);
            $empty='برای دریافت لینک هدیه، اکانت خریداری‌شده‌تان را به «اکانت‌های من» اضافه کنید.';
            if ($action==='new') {
                $rows=[];
                foreach (array_intersect_key(Message::SERVICE_OPTIONS,$sources) as $key=>$name) {
                    $rows[]=[$name,"issue:$id:$key"];
                }
                $send($rows?'سرویس هدیه را انتخاب کنید.':$empty,[...$rows,$back]);
                return;
            }
            $back=[BotAccounts::BACK,$campaigns->count()>1?'menu':'home'];
            $services=$plans->pluck('service_type');
            $traffic=$services->contains(fn($service)=>$service!=='smartdns');
            $volume=$traffic?Message::bytes($r['mb']*1048576):'نامحدود';
            $description="📦 حجم هدیه: <b>$volume</b>\n⏳ اعتبار هدیه: <b>".Message::display((string)$r['hours']).' ساعت از فعال‌سازی</b>';
            $rewards=[];
            if ($traffic) $rewards[]='<b>'.Message::display((string)$r['reward']).' گیگابایت</b> برای سرویس‌های ترافیکی';
            if ($services->contains('smartdns')) $rewards[]='<b>'.Message::display((string)$r['dns_reward']).' روز</b> برای Smart DNS';
            if ($rewards) $description.="\n🏆 پاداش معرفی: ".implode(' / ',$rewards);
            $rows=$sources?[['🎁 دریافت لینک هدیه برای دوستان','new:'.$id]]:[];
            $send("🎁 <b>".e($c->title)."</b>\n\n".$description.($sources?'':"\n\n".$empty),
                [...$rows,[self::HISTORY,'history:0:show:'.$id],['📜 شرایط رویداد','terms:'.$id],$back]);
        } catch (\DomainException $e) {
            $prompt=0;
            $message=$e->getMessage()===Gifts::WALLET_ERROR
                ? "در حال حاضر امکان فعال‌سازی هدیه وجود ندارد.\n\nلطفاً کمی بعد دوباره تلاش کنید یا با پشتیبانی تماس بگیرید."
                : $e->getMessage();
            $send('⚠️ '.e($message),[$back]);
        } catch (\Throwable $e) {
            $prompt=0;
            Log::warning('growth.bot',['type'=>$e::class,'setting'=>$b->id]);
            $send('⚠️ انجام عملیات ممکن نشد. دوباره تلاش کنید.',[$back]);
        } finally {
            if ($callback && $prompt) $api->dismissGrowthPrompt($chat,$prompt);
        }
    }
}
