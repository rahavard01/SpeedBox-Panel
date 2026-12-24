<?php

namespace App\Services\Growth;

use App\Models\UserBotSetting;
use App\Services\{SubscriptionServiceType,PartnerTariffAccessService,PanelPricingService,AccountTariffResolver};
use App\Services\UserBot\UserBotOffers;
use Illuminate\Support\Facades\{DB,Schema};

final class Campaigns
{
    const GB = 1073741824;
    const CONDITIONS = ['link_hours','minimum'];
    private const PERIODS = ['1m'=>30,'3m'=>90,'6m'=>180,'12m'=>365];

    // Older events used global defaults, even if their JSON retained obsolete fields.
    public static function giftRules(array $rules, array $defaults): array
    {
        foreach (self::CONDITIONS as $key) {
            if (empty($rules['event_conditions']) || !isset($rules[$key])) {
                $rules[$key] = $defaults[$key];
            }
        }
        return $rules;
    }

    public static function rules(object $campaign): array
    {
        return json_decode($campaign->rules,true,flags:JSON_THROW_ON_ERROR);
    }

    // No HTTP parameter, host header or bot credential can enable the test workspace.
    public static function preview(?UserBotSetting $bot): bool
    {
        return base_path()==='/www/wwwroot/panel-speedbox-test'
            && (!$bot?->campaignsAvailable() || !$bot->is_enabled);
    }

    public const PREVIEW_SETTINGS = 2;

    public static function costs(bool $lock=false,bool $preview=false): array
    {
        $q=DB::table('growth_settings')->where('id',1);
        $value=($lock?$q->lockForUpdate():$q)->value('costs');
        if ($preview) {
            $test=DB::table('growth_settings')->where('id',self::PREVIEW_SETTINGS);
            $value=($lock?$test->lockForUpdate():$test)->value('costs')??$value;
        }
        $c=json_decode($value,true,flags:JSON_THROW_ON_ERROR);
        // Old monthly subsidies, manual rates and profit thresholds must never
        // flow into a newly issued invitation.
        $defaults = ['minimum' => 30, 'link_hours' => 72, 'version' => 1];
        return array_intersect_key($c, $defaults) + $defaults;
    }

    // One billing source for both the estimate and the locked invitation.
    // Money is rounded up once per gift/reward, not for each day or MB.
    private static function rate(UserBotSetting $bot,object $plan): ?array
    {
        $dns=$plan->service_type==='smartdns';
        $key=$dns?$plan->plan_key:($plan->group_type==='volume'?'volume_gig':'gig');
        $units=$dns?(self::PERIODS[$key]??0):1;
        if (!$units || ($dns && $plan->group_type!=='time')) return null;
        $price=app(PanelPricingService::class)->quoteUnitPrice($bot->owner_id,$key,$plan->group_id);
        if (!is_numeric($price) || $price<0 || (int)$price!=$price) return null;
        return ['price'=>(int)$price,'units'=>$units];
    }

    public static function estimates(UserBotSetting $bot): array
    {
        $rates=$seen=[];
        foreach (self::plans([],$bot) as $plan) {
            $type=$plan->service_type==='smartdns'?'dns':'traffic';
            $key=$plan->group_id.':'.($type==='dns'?$plan->plan_key:$type);
            if (isset($seen[$key])) continue;
            $seen[$key]=true;
            $rate=self::rate($bot,$plan);
            if (!$rate) continue;
            $old=$rates[$type]??null;
            if (!$old || $rate['price']*$old['units']>$old['price']*$rate['units']) $rates[$type]=$rate;
        }
        return $rates;
    }

    public static function sourceRate(UserBotSetting $bot,object $account,$plans): array
    {
        $group=app(AccountTariffResolver::class)->group($account);
        $service=SubscriptionServiceType::of($account);
        $key=$account->account_plan_key??'';
        $plan=$plans->first(fn($p)=>(int)$p->group_id===(int)($group->id??0) && $p->service_type===$service
            && ($service!=='smartdns' || $p->plan_key===($key==='1m_noexp'?'1m':$key)));
        $rate=$plan?self::rate($bot,$plan):null;
        self::require((bool)$rate,'تعرفه پنل برای این اکانت در دسترس نیست.');
        return $rate+['group_id'=>$group->id];
    }

    public static function amounts(array $r,array $rate): array
    {
        $dns=$r['service']==='smartdns';
        $numerator=$rate['price']*($dns?$r['hours']:$r['mb']);
        $denominator=$rate['units']*($dns?24:1024);
        $trial=intdiv($numerator+$denominator-1,$denominator);
        $reward=intdiv($rate['price']*$r['reward']+$rate['units']-1,$rate['units']);
        return ['trial'=>$trial,'reward'=>$reward,'max'=>$trial+$reward];
    }

    public static function charges(array $snap,string $stage): array
    {
        $a=$snap['tariff']??$snap['amounts'];
        if (!empty($snap['pay_as_used']) && $stage==='issued') return [0,0];
        if (!empty($snap['pay_as_used']) && $stage==='ready') $stage='claimed';
        $gross=match($stage){
            'expired'=>0,'trial','closed','excluded','void'=>$a['trial'],
            'pending','ready','lapsed'=>$a['max']-$a['reward'],default=>$a['max']
        };
        $net=intdiv($gross*$snap['percent']+99,100);
        return [$net,isset($snap['tariff'])?$gross-$net:0];
    }

    public static function available(UserBotSetting $bot): bool
    {
        return $bot->id>0 && $bot->is_enabled && !$bot->active_users_only && $bot->campaignsAvailable()
            && preg_match('/^[a-zA-Z0-9_]{5,32}$/D',(string)$bot->bot_username);
    }

    public static function owned(UserBotSetting $bot)
    {
        return DB::table('growth_campaigns')->where(['setting_id'=>$bot->id,'owner_id'=>$bot->owner_id]);
    }

    public static function live(UserBotSetting $bot)
    {
        if (!self::available($bot) || !Schema::hasColumn('growth_campaigns','setting_id')) return collect();
        return self::owned($bot)->where('active',1)->where('starts','<=',time())->where('ends','>',time())->orderBy('id')->get()
            ->filter(function ($campaign) {
                $rules = self::rules($campaign);
                return ($rules['kind'] ?? 'friends') === 'friends' && !isset($rules['budget']);
            })->values();
    }

    public static function plans(array $rules,UserBotSetting $bot)
    {
        $owner=DB::table('panel_users')->find($bot->owner_id);
        if (!$owner || $owner->banned) return collect();
        $access=app(PartnerTariffAccessService::class);
        $available=!$bot->exists && self::preview($bot)?null:app(UserBotOffers::class)->plans($bot)->pluck('plan_key')->flip();
        return DB::table('panel_plan as pp')->join('panel_tariff_groups as g','pp.tariff_group_id','=','g.id')
            ->join('v2_plan as p','p.id','=','pp.v2_plan_id')
            ->where('pp.enable',1)->where('g.enable',1)
            ->whereIn('pp.plan_key',['volume_gig','1m','3m','6m','12m'])
            ->when(isset($rules['plans']),fn($q)=>$q->whereIn('pp.id',$rules['plans']))
            ->get(['pp.id','pp.plan_key','g.id as group_id','g.group_type','g.is_default','p.id as plan_id','p.service_type'])
            ->filter(function($p)use($available,$owner,$access,$rules){
                $p->service_type=SubscriptionServiceType::of($p);
                if (isset($rules['service']) && $p->service_type!==$rules['service']) return false;
                return ($available===null || $available->has($p->group_id.'_'.$p->plan_key) || ($p->is_default && $available->has($p->plan_key)))
                    && $access->canSeeTariffGroup($owner,$p->group_id) && $access->canCreateType($owner,$p->group_type);
            })->sortBy('id')->values();
    }

    public static function require(bool $ok,string $message='این دعوت در دسترس نیست.'): void
    {
        if (!$ok) throw new \DomainException($message);
    }
}
