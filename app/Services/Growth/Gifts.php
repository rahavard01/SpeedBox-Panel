<?php

namespace App\Services\Growth;

use App\Models\{UserBotSetting, UserBotSession, WireGuardInstance};
use App\Services\{PanelAccountOwnership, SubscriptionValidity, TransactionLogger, V2UserCreator, WireGuardCapacity};
use App\Services\UserBot\BotAccounts;
use Illuminate\Support\Facades\DB;

final class Gifts
{
    public const PLAN_NAME='هدیه به دوستان';
    public const WALLET_ERROR='اعتبار مشارکت فروشنده کافی نیست.';

    public static function key(UserBotSession $s): string
    {
        Campaigns::require((bool)$s->telegram_user_id && (string)$s->telegram_user_id===(string)$s->telegram_chat_id);
        return hash_hmac('sha256','gift:'.$s->telegram_user_id,config('app.key'));
    }

    public static function history(UserBotSession $s)
    {
        return DB::table('growth_gifts')->where(['sender'=>$s->id,'setting_id'=>$s->setting_id]);
    }

    public static function isTrial(object $user): bool
    {
        return ($user->account_plan_key??'')==='test' && \Illuminate\Support\Facades\Schema::hasTable('growth_gifts')
            && DB::table('growth_gifts')->where('trial_id',$user->id)->exists();
    }

    public static function owned(UserBotSetting $b,UserBotSession $s,?string $service=null,bool $wheel=false)
    {
        $ids=DB::table('user_bot_orders')->where(['session_id'=>$s->id,'setting_id'=>$b->id,'status'=>'done'])
            ->where(fn($q)=>$q->where('order_type','buy_account')
                ->orWhere(fn($q)=>$q->where('order_type','renew_account')
                    ->whereIn('target_user_id',DB::table('growth_gifts')->where(['recipient'=>$s->id,'setting_id'=>$b->id])->select('trial_id'))))
            ->whereNotNull('payment_confirmed_at')->where('amount','>',0)->where('plan_key','not like','%test')
            ->pluck('target_user_id')->filter()->all();
        if ($wheel && \Illuminate\Support\Facades\Schema::hasTable(WheelRules::TABLE)) {
            $awards=DB::table(WheelRules::TABLE)->where(['setting_id'=>$b->id,'owner_id'=>$b->owner_id,'kind'=>'account','player'=>$s->telegram_user_id])->select('account_id');
            $renewed=DB::table('user_bot_orders')->where(['session_id'=>$s->id,'setting_id'=>$b->id,'status'=>'done'])
                ->where(fn($q)=>$q->where('order_type','renew_account')->orWhere(fn($volume)=>$volume
                    ->where('order_type','buy_traffic')->where('plan_key','like','%volume_gig')))
                ->whereNotNull('payment_confirmed_at')->where('amount','>',0)->where('plan_key','not like','%test')
                ->whereIn('target_user_id',$awards)->pluck('target_user_id')->all();
            $ids=array_merge($ids,$renewed);
        }
        if (!$ids) return collect();
        $owner=DB::table('panel_users')->find($b->owner_id);
        if (!$owner || $owner->banned) return collect();
        return (new BotAccounts($b,$s))->entries()->filter(function($entry)use($ids,$owner,$service){
            $u=$entry->user;
            return in_array($u->id,$ids) && ($u->account_plan_key??'')!=='test' && !$u->banned && (!$service || ($u->service_type??'v2ray')===$service)
                && SubscriptionValidity::unexpired($u->expired_at) && PanelAccountOwnership::unambiguous($u->email,$owner)
                && (($u->service_type??'v2ray')==='smartdns' ? $u->expired_at>0 : $u->transfer_enable>$u->u+$u->d);
        })->keyBy('user.id');
    }

    // One choice per service. Resolve the linked account and its price again under the campaign lock.
    public static function sources(UserBotSetting $bot,UserBotSession $session,$plans): array
    {
        $choices=[];
        foreach (self::owned($bot,$session)->sortKeys() as $entry) {
            $option=\App\Services\BotAccountMessages::serviceOption($entry->user->service_type??'v2ray');
            if (isset($choices[$option])) continue;
            try {
                $rate=Campaigns::sourceRate($bot,$entry->user,$plans);
                $choices[$option]=[$entry,$rate];
            } catch (\DomainException) {
                // A different linked account may still have an available tariff.
            }
        }
        return $choices;
    }

    public static function grantMeta(array $r,bool $trial=false,?int $account=null): array
    {
        $dns=$r['service']==='smartdns';
        if ($trial) {
            $value=$dns?$r['hours']:$r['mb'];
            $unit=$dns?'ساعت':'مگابایت';
            if ($dns && $value%24===0) { $unit='روز'; $value/=24; }
            if (!$dns && $value%1024===0) { $unit='گیگ'; $value/=1024; }
        } else {
            $value=$r['reward'];
            $unit=$dns?'روز':'گیگ';
        }
        $meta=['operator_source'=>'telegram_bot','grant_quantity'=>$value,'grant_unit'=>$unit];
        if($account) $meta+=['user_ids'=>[$account],'received_at'=>now()->toDateTimeString()];
        return $meta;
    }

    public static function label(string $type,array $meta): ?string
    {
        if (isset($meta['wheel_prize'])) {
            $action=match ($type) {'gift_hold'=>'رزرو هزینه','gift_release'=>'آزادسازی رزرو',default=>'جایزه'};
            return $action.' گردونه شانس · '.$meta['wheel_prize'];
        }
        if($type==='league_prize') return 'جایزه لیگ نمایندگان';
        if($type==='campaign_reward' && isset($meta['title'])) return 'پاداش «'.$meta['title'].'»';
        if(!in_array($type,['gift_trial','gift_reward']) || !isset($meta['grant_quantity'],$meta['grant_unit'],$meta['campaign_title'])) return null;
        $amount=strtr((string)$meta['grant_quantity'],array_combine(range(0,9),preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY)));
        return $amount.' '.$meta['grant_unit'].($type==='gift_trial'?' هدیه':' پاداش').' «'.$meta['campaign_title'].'»';
    }

    // Bind only a delivered reward to its actual destination, never to the source by assumption.
    public static function delivered(object $gift,int $account,array $rules): void
    {
        $q=DB::table('panel_transactions')->where(['panel_user_id'=>$gift->owner_id,'reference_type'=>'growth_gift',
            'reference_id'=>$gift->id,'type'=>'gift_reward','status'=>'success']);
        $tx=$q->lockForUpdate()->first();
        $details=self::grantMeta($rules,false,$account);
        if(!$tx){
            self::wallet($gift->owner_id,$gift->id,0,'gift_reward',$details);
            return;
        }
        $q->where('id',$tx->id)->update(['meta'=>json_encode($details+json_decode($tx->meta,true),JSON_THROW_ON_ERROR)]);
    }

    // Called under the invitation lock. Positive deltas release an unused hold.
    public static function wallet(int $ownerId,int $gift,int $delta,string $type='gift_hold',array $details=[]): void
    {
        if (!$delta && !$details) return;
        $owner=DB::table('panel_users')->lockForUpdate()->find($ownerId);
        Campaigns::require($owner && ($delta>=0 || (!$owner->banned && $owner->credit>=-$delta)),self::WALLET_ERROR);
        $after=bcadd((string)$owner->credit,(string)$delta,0);
        $logger=app(TransactionLogger::class);
        $campaign=DB::table('growth_campaigns as c')->join('growth_gifts as g','g.campaign_id','=','c.id')
            ->where('g.id',$gift)->value('c.title');
        $id=$logger->start(['panel_user_id'=>$ownerId,'amount'=>abs($delta),'direction'=>$delta>0?'credit':'debit',
            'type'=>$delta>0?'gift_release':$type,'reference_type'=>'growth_gift','reference_id'=>$gift,
            'balance_before'=>$owner->credit,'balance_after'=>$after,'idempotency_key'=>$details?'gift:'.$gift.':'.$type:null,
            'meta'=>$details+['gift_id'=>$gift,'source'=>'growth','campaign_title'=>$campaign]]);
        if ($delta) DB::table('panel_users')->where('id',$ownerId)->update(['credit'=>$after]);
        $logger->finalize($id);
    }

    public static function requestHash(UserBotSession $session,string $callback): string
    {
        return hash('sha256',$session->id.':'.$callback);
    }

    private static function token(string $request): string
    {
        return substr(hash_hmac('sha256',$request,config('app.key')),0,40);
    }

    // Back navigation must never issue another invitation.
    public static function existingUrl(UserBotSetting $bot,UserBotSession $session,object $gift): string
    {
        $token=self::token($gift->request_hash);
        Campaigns::require($gift->setting_id==$bot->id && $gift->owner_id==$bot->owner_id && $gift->sender==$session->id
            && $gift->sender_key===self::key($session) && hash_equals($gift->secret_hash,hash('sha256',$token)));
        Campaigns::require($gift->state==='issued' && $gift->expires>time(),'این هدیه مصرف شده یا مهلت آن تمام شده است.');
        return 'https://t.me/'.$bot->bot_username.'?start=g_'.$token;
    }

    public function issue(UserBotSetting $b,UserBotSession $s,int $campaign,int|string $source,string $callback): string
    {
        return DB::transaction(function()use($b,$s,$campaign,$source,$callback){
            $costs=Campaigns::costs(true);
            $c=Campaigns::owned($b)->lockForUpdate()->find($campaign);
            $bot=UserBotSetting::lockForUpdate()->find($b->id);
            Campaigns::require($bot && $bot->owner_id==$b->owner_id && $s->setting_id==$bot->id && Campaigns::available($bot)
                && $c && $c->active && $c->starts<=time() && time()<$c->ends);
            $r=Campaigns::rules($c);
            Campaigns::require(!isset($r['budget']),'ابتدا شرایط جدید رویداد را تأیید کنید.');
            Campaigns::require(($r['kind']??'friends')==='friends');
            $direct=$bot->owner_type==='admin';
            $sender=self::key($s);
            $request=self::requestHash($s,$callback);
            $token=self::token($request);
            $url='https://t.me/'.$bot->bot_username.'?start=g_'.$token;
            if (DB::table('growth_gifts')->where('request_hash',$request)->exists()) return $url;
            $plans=Campaigns::plans([],$bot);
            if (is_int($source)) {
                // Support existing Telegram buttons issued before service selection.
                $entry=self::owned($bot,$s)->get($source);
                Campaigns::require((bool)$entry,'حساب خریداری‌شده فعال پیدا نشد.');
                $rate=Campaigns::sourceRate($bot,$entry->user,$plans);
            } else {
                $choice=self::sources($bot,$s,$plans)[$source]??null;
                Campaigns::require((bool)$choice,'برای این سرویس اکانت فعال با تعرفه قابل ارائه پیدا نشد.');
                [$entry,$rate]=$choice;
                $source=$entry->user->id;
            }
            $service=$entry->user->service_type??'v2ray';
            Campaigns::require($plans->contains('service_type',$service),'برای این سرویس تعرفه فعال پیدا نشد.');
            $r['service']=$service;
            if ($service==='smartdns') $r['reward']=$r['dns_reward'];
            unset($r['days'],$r['hold'],$r['count']);
            $r=Campaigns::giftRules($r,$costs);
            $amounts=Campaigns::amounts($r,$rate);
            $now=time();
            $month=\App\Support\JalaliDateFormatter::format(now(),'Y-m');
            $snapshot=['referral_v2'=>true,'pay_as_used'=>true,'panel_rate'=>$rate,'rules'=>$r,'costs'=>$costs,'amounts'=>$amounts,'percent'=>$direct?0:100,
                'plans'=>$plans->all(),'revision'=>$c->revision,'multi'=>true];
            if (!$direct) $snapshot['tariff']=$amounts;
            DB::table('growth_gifts')->insert(['month'=>$month,'campaign_id'=>$c->id,'owner_id'=>$bot->owner_id,
                'setting_id'=>$bot->id,'sender'=>$s->id,'sender_key'=>$sender,'source_id'=>$source,
                'request_hash'=>$request,'secret_hash'=>hash('sha256',$token),'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),
                'expires'=>time()+3600*$r['link_hours'],'next_check'=>time()+3600*$r['link_hours'],
                'reserved'=>0,'partner_cost'=>0,'sponsored'=>0,'promotion'=>null,'created_at'=>now(),'updated_at'=>now()]);
            return $url;
        },3);
    }

    public function find(UserBotSetting $b,string $token,bool $lock=false): object
    {
        $q=DB::table('growth_gifts')->where(['setting_id'=>$b->id,'owner_id'=>$b->owner_id,'secret_hash'=>hash('sha256',$token)]);
        $g=($lock?$q->lockForUpdate():$q)->first();
        Campaigns::require((bool)$g);
        return $g;
    }

    public function activate(UserBotSetting $b,UserBotSession $s,string $token): object
    {
        return DB::transaction(function()use($b,$s,$token){
            $g=$this->find($b,$token,true);
            $key=self::key($s);
            Campaigns::require($s->setting_id==$b->id && $key!==$g->sender_key && Campaigns::available($b));
            if ($g->recipient==$s->id && $g->recipient_key===$key) {
                $u=DB::table('v2_user')->find($g->trial_id);
                Campaigns::require($u && $u->expired_at>time() && !$u->banned && $u->created_at==$g->activated && ($u->service_type??'v2ray')===json_decode($g->snapshot)->rules->service
                    && $u->account_plan_key==='test' && hash_equals($g->trial_hash,hash('sha256',$u->token))
                    && $u->expired_at<=$g->activated+3600*json_decode($g->snapshot)->rules->hours);
                return $u;
            }
            Campaigns::require($g->state==='issued' && time()<$g->expires,'این هدیه مصرف شده یا مهلت آن تمام شده است.');
            $ids=UserBotSession::where('setting_id',$b->id)->where('telegram_chat_id',$s->telegram_chat_id)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            Campaigns::require($ids->contains($s->id));
            if (\Illuminate\Support\Facades\Schema::hasTable('growth_events')) {
                Campaigns::require(!Tools::events('trial')->where('setting',$b->id)->where('event_key','trial:'.$key)->exists(),'این هدیه ویژه کاربران جدید است.');
            }
            Campaigns::require(!DB::table('growth_gifts')->where('setting_id',$b->id)->where('recipient_key',$key)->exists()
                && !DB::table('user_bot_accounts')->whereIn('session_id',$ids)->exists()
                && !UserBotSession::whereIn('id',$ids)->where('is_logged_in',1)->exists()
                && (string)$b->owner_telegram_chat_id!==(string)$s->telegram_chat_id
                && !DB::table('user_bot_orders')->where('setting_id',$b->id)->whereIn('session_id',$ids)
                    ->where(fn($q)=>$q->whereNull('order_type')->orWhere('order_type','!=','store'))
                    ->where(fn($q)=>$q->whereNotNull('payment_confirmed_at')
                    ->orWhereNotIn('status',['rejected','cancelled','expired','invalid','failed']))->exists(),'این هدیه ویژه کاربران جدید است.');
            $snap=json_decode($g->snapshot,true);
            $r=$snap['rules'];
            $owner=DB::table('panel_users')->lockForUpdate()->find($b->owner_id);
            Campaigns::require($owner && !$owner->banned);
            $p=Campaigns::plans($r,$b)->first(fn($p)=>
                (empty($snap['referral_v2']) || $p->group_id==$snap['panel_rate']['group_id'])
                && collect($snap['plans'])->contains(fn($v)=>$v['id']==$p->id && $v['plan_id']==$p->plan_id));
            Campaigns::require((bool)$p,'تعرفه هدیه اکنون در دسترس نیست.');
            DB::table('growth_gifts')->where('id',$g->id)->update(['recipient_key'=>$key]);
            if ($r['service']==='wireguard') {
                $plan=DB::table('v2_plan')->lockForUpdate()->find($p->plan_id);
                $instance=WireGuardInstance::lockForUpdate()->findOrFail($plan->wireguard_instance_id);
                Campaigns::require(WireGuardCapacity::check($instance,1),'ظرفیت وایرگارد تکمیل شده است.');
            }
            $actual=!empty($snap['pay_as_used']);
            [$share,$sponsor]=Campaigns::charges($snap,'trial');

            $created=app(V2UserCreator::class)->createUsersWithUsername((string)$owner->code,$p->plan_id,1,'test',false,null,[
                'account_plan_name'=>self::PLAN_NAME,'account_group_type'=>$p->group_type,
                'account_tariff_group_id'=>$p->group_id,'account_plan_key'=>'test',
                'growth_trial'=>new TrialGrant($r['service'],$r['hours'],$r['mb']),
            ],$owner->id);
            Campaigns::require(!empty($created['created'][0]['id']),'فعلاً امکان ساخت هدیه وجود ندارد.');
            $u=DB::table('v2_user')->find($created['created'][0]['id']);
            Campaigns::require(PanelAccountOwnership::unambiguous($u->email,$owner));
            if ($actual) self::wallet($g->owner_id,$g->id,-$share,'gift_trial',self::grantMeta($r,true,$u->id));
            DB::table('growth_gifts')->where('id',$g->id)->update(['recipient'=>$s->id,'state'=>'trial','trial_id'=>$u->id,
                'trial_hash'=>hash('sha256',$u->token),'partner_spent'=>$share,'sponsor_spent'=>$sponsor,
                'partner_cost'=>$actual?$share:$g->partner_cost,'sponsored'=>$actual?$sponsor:$g->sponsored,
                'activated'=>$u->created_at,'deadline'=>$actual?null:time()+86400*$r['days'],'spent'=>$snap['amounts']['trial'],
                'not_before_order'=>DB::table('user_bot_orders')->where(['setting_id'=>$b->id,'session_id'=>$s->id])->max('id')??0,'next_check'=>time(),'updated_at'=>now()]);
            $accounts=new BotAccounts($b,$s);
            $link=$accounts->save($u->id,\App\Utils\Helper::getSubscribeUrl($u->token));
            Campaigns::require($accounts->select((object)['link'=>$link,'user'=>$u]),'ثبت اکانت هدیه انجام نشد.');
            return $u;
        },3);
    }
}
