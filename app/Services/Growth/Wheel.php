<?php

namespace App\Services\Growth;

use App\Models\{UserBotSession, UserBotSetting, WireGuardInstance};
use App\Services\{PanelAccountActionService, TransactionLogger, SubscriptionValidity, TariffConnectionPolicy, WireGuardCapacity};
use App\Services\UserBot\BotAccounts;
use App\Utils\Helper;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Schema};

final class Wheel
{
    public const LOW = 'اعتبار برگزارکننده برای جوایز گردونه کافی نیست';
    public const INACTIVE = 'در حال حاضر گردونه فعالی وجود ندارد';
    public const NO_ACCOUNT = 'برای شرکت در گردونه به یک اکانت ترافیکی فعال خریداری‌شده از همین ربات نیاز دارید';

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('Asia/Tehran');
    }

    public static function live(UserBotSetting $bot, bool $lock=false): ?object
    {
        if (!$bot->is_enabled || !$bot->campaignsAvailable() || !Schema::hasTable(WheelRules::TABLE)) return null;
        return Campaigns::owned($bot)->where('rules->kind','wheel')->whereNull('rules->removed_at')
            ->where('active',true)->where('starts','<=',time())->where('ends','>',time())
            ->when($lock,fn($q)=>$q->lockForUpdate())->first();
    }

    public static function history(UserBotSetting $bot, UserBotSession $s)
    {
        Campaigns::require($s->setting_id==$bot->id && $s->telegram_user_id>0 &&
            (string)$s->telegram_user_id===(string)$s->telegram_chat_id && $s->state!=='manager' &&
            $s->telegram_user_id!=$bot->owner_telegram_chat_id, 'گردونه در دسترس نیست');
        return DB::table(WheelRules::TABLE)->where(['setting_id'=>$bot->id,'owner_id'=>$bot->owner_id,'player'=>$s->telegram_user_id]);
    }

    public static function targets(UserBotSetting $bot, UserBotSession $s, ?object $spin=null)
    {
        [$entries]=GiftSettlement::destinations($bot,$s,null);
        $plans=Campaigns::plans([],$bot);
        $rates=$spin ? json_decode($spin->rates,true,flags:JSON_THROW_ON_ERROR) : null;
        return $entries->filter(function($entry) use($bot,$plans,$rates) {
            if (($entry->user->service_type??'')==='smartdns') return false;
            try {
                $rate=Campaigns::sourceRate($bot,$entry->user,$plans);
            } catch (\DomainException) {
                return false;
            }
            $entry->group=(int)$rate['group_id'];
            if ($rates!==null && !isset($rates[$entry->group])) return false;
            $entry->price=$bot->owner_type==='admin' ? 0 : (int)($rates[$entry->group]??$rate['price']);
            return true;
        });
    }

    private static function amount(int $mb, int $rate): int
    {
        return (int)bcdiv(bcadd(bcmul((string)$rate,(string)$mb,0),'1023',0),'1024',0);
    }

    private static function charge(object $spin, int $value, string $type, ?int $account=null): void
    {
        $owner=DB::table('panel_users')->lockForUpdate()->find($spin->owner_id);
        $after=bcsub((string)$owner->credit,(string)$value,0);
        Campaigns::require($value<=0 || $after>=0,self::LOW);
        $logger=app(TransactionLogger::class);
        $id=$logger->start(['panel_user_id'=>$owner->id,'type'=>$type,'amount'=>abs($value),
            'direction'=>$value<0?'credit':'debit','reference_type'=>'growth_wheel','reference_id'=>$spin->id,
            'balance_before'=>$owner->credit,'balance_after'=>$after,'idempotency_key'=>"wheel:{$spin->id}:$type",
            'meta'=>['wheel_prize'=>$spin->prize,'campaign_title'=>WheelRules::TITLE,'operator_source'=>'telegram_bot',
                'user_ids'=>$account?[$account]:[], 'received_at'=>$account?now()->toDateTimeString():null]]);
        if ($value) DB::table('panel_users')->where('id',$owner->id)->update(['credit'=>$after]);
        $logger->finalize($id);
    }

    private static function deliver(object $spin, object $target): void
    {
        $cost=self::amount($spin->mb,$target->price);
        if ($spin->held) self::charge($spin,-$spin->held,'gift_release');
        self::charge($spin,$cost,'gift_reward',$target->user->id);
        DB::table('v2_user')->where('id',$target->user->id)->increment('transfer_enable',$spin->mb*1048576,['updated_at'=>time()]);
        DB::table(WheelRules::TABLE)->where('id',$spin->id)->update([
            'spent'=>$cost,'held'=>0,'account_id'=>$target->user->id,'updated_at'=>now()
        ]);
    }

    public static function claim(UserBotSetting $bot, UserBotSession $s, int $id, int $account): object
    {
        return DB::transaction(function() use($bot,$s,$id,$account) {
            $spin=self::history($bot,$s)->where('kind','traffic')->whereNull('account_id')->lockForUpdate()->find($id);
            Campaigns::require((bool)$spin,'این جایزه قابل دریافت نیست');
            DB::table('panel_users')->lockForUpdate()->find($bot->owner_id);
            DB::table('v2_user')->lockForUpdate()->find($account);
            $target=self::targets($bot,$s,$spin)->get($account);
            Campaigns::require((bool)$target,'این اکانت در حال حاضر امکان دریافت جایزه را ندارد');
            self::deliver($spin,$target);
            return self::history($bot,$s)->find($id);
        },3);
    }

    private static function capacity(array $slots): void
    {
        $message='ظرفیت یکی از جوایز تکمیل شده است، شانس امروز شما محفوظ است';
        foreach (collect($slots)->where('type','account')->unique('tariff')->sortBy('plan') as $slot) {
            $plan=DB::table('v2_plan')->lockForUpdate()->find($slot['plan']);
            Campaigns::require((bool)$plan,$message);
            if ($plan->capacity_limit!==null) {
                $active=DB::table('v2_user')->where('plan_id',$plan->id)
                    ->tap(fn($q)=>SubscriptionValidity::whereUnexpired($q))->count();
                Campaigns::require($active<(int)$plan->capacity_limit,$message);
            }
            if ($slot['service']==='wireguard') {
                $limit=app(TariffConnectionPolicy::class)->resolve($plan->id,$slot['group'],$slot['key']);
                $instance=WireGuardInstance::lockForUpdate()->find($plan->wireguard_instance_id);
                Campaigns::require($instance && WireGuardCapacity::check($instance,$limit),$message);
            }
        }
    }

    public static function play(UserBotSetting $bot, UserBotSession $s, int $campaign, string $day): object
    {
        return DB::transaction(function() use($bot,$s,$campaign,$day) {
            $fresh=UserBotSetting::where('owner_id',$bot->owner_id)->lockForUpdate()->find($bot->id);
            $event=$fresh ? self::live($fresh,true) : null;
            Campaigns::require($event && $event->id==$campaign,self::INACTIVE);
            Campaigns::require($day===self::today()->toDateString(),'لطفاً گردونه را دوباره باز کنید');
            $history=self::history($fresh,$s);
            Campaigns::require(!(clone $history)->where('play_day',$day)->lockForUpdate()->first(),'شانس امروزتان را استفاده کرده‌اید');
            $owner=DB::table('panel_users')->lockForUpdate()->find($fresh->owner_id);
            Campaigns::require($owner && !$owner->banned && $s->is_logged_in,self::NO_ACCOUNT);
            $ids=(new BotAccounts($fresh,$s))->links()->pluck('user_id');
            DB::table('v2_user')->whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
            $targets=self::targets($fresh,$s);
            Campaigns::require($targets->isNotEmpty(),self::NO_ACCOUNT);
            $rates=$targets->pluck('price','group')->all();
            $slots=WheelRules::resolve($fresh,Campaigns::rules($event)['slots']);
            $max=0;
            foreach ($slots as $slot) {
                $max=max($max,$slot['cost']??self::amount($slot['mb']??0,max($rates)));
            }
            Campaigns::require($owner->role==1 || $owner->credit>=$max,self::LOW);
            self::capacity($slots);
            $index=WheelRules::pick($slots,random_int(1,10000));
            $slot=$slots[$index];
            $id=DB::table(WheelRules::TABLE)->insertGetId([
                'setting_id'=>$fresh->id,'owner_id'=>$owner->id,'campaign_id'=>$event->id,'player'=>$s->telegram_user_id,
                'play_day'=>$day,'slot'=>$index,'kind'=>$slot['type'],'prize'=>$slot['label'],'mb'=>$slot['mb']??0,
                'rates'=>$slot['type']==='traffic'?json_encode($rates,JSON_THROW_ON_ERROR):null,'created_at'=>now(),'updated_at'=>now(),
            ]);
            $spin=(clone $history)->find($id);
            if ($slot['type']==='account') {
                $result=app(PanelAccountActionService::class)->createAccountForPanelUser($owner,$slot['key'],1,$slot['group'],$slot['gb']?:null,false,'telegram_bot');
                Campaigns::require(!empty($result['ok']),'ساخت اکانت فعلاً ممکن نیست، شانس شما محفوظ است');
                $account=DB::table('v2_user')->find($result['created'][0]['id']);
                Campaigns::require($account && $account->plan_id==$slot['plan'] && ($account->service_type??'v2ray')===$slot['service'],'تعرفه تغییر کرده است');
                (new BotAccounts($fresh,$s))->save($account->id,Helper::getSubscribeUrl($account->token));
                $tx=DB::table('panel_transactions')->find($result['transaction_id']);
                Campaigns::require($tx && (int)$tx->amount===($owner->role==1?0:$slot['cost']),'هزینه تعرفه تغییر کرده است');
                $meta=['wheel_prize'=>$spin->prize,'wheel_spin'=>$id]+(array)json_decode($tx->meta,true);
                DB::table('panel_transactions')->where('id',$tx->id)->update(['meta'=>json_encode($meta,JSON_THROW_ON_ERROR)]);
                DB::table(WheelRules::TABLE)->where('id',$id)->update(['account_id'=>$account->id,'spent'=>$tx->amount]);
            } elseif ($slot['type']==='traffic') {
                if ($targets->count()===1) {
                    self::deliver($spin,$targets->first());
                } else {
                    $held=self::amount($spin->mb,max($rates));
                    if ($held) self::charge($spin,$held,'gift_hold');
                    DB::table(WheelRules::TABLE)->where('id',$id)->update(['held'=>$held]);
                }
            }
            return $history->find($id);
        },3);
    }
}
