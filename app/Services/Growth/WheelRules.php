<?php

namespace App\Services\Growth;

use App\Models\UserBotSetting;
use App\Services\{PanelPricingService, SubscriptionServiceType};
use Illuminate\Support\Facades\DB;

final class WheelRules
{
    public const TITLE = 'گردونه شانس';
    public const TABLE = 'growth_wheel_spins';

    public static function catalog(UserBotSetting $bot): array
    {
        $plans = Campaigns::plans([], $bot)->reject(fn($p) => $p->service_type === 'smartdns');
        $groups = DB::table('panel_tariff_groups')->whereIn('id', $plans->pluck('group_id'))->get()->keyBy('id');
        $services = DB::table('v2_plan')->whereIn('id', $plans->pluck('plan_id'))->get()->keyBy('id');
        $catalog = [];
        foreach ($plans as $plan) {
            $group = $groups->get($plan->group_id);
            $service = $services->get($plan->plan_id);
            $volume = $plan->plan_key === 'volume_gig';
            if (!$group || !$service || $volume !== ($group->group_type === 'volume')) continue;
            $gb = $volume ? null : (float)preg_replace('/[^\d.]/', '', (string)$service->transfer_enable);
            if (!$volume && !$gb) continue;
            $price = app(PanelPricingService::class)->quoteUnitPrice($bot->owner_id, $plan->plan_key, $group->id);
            if (!is_numeric($price) || $price < 0) continue;
            $title = $group->name.' · '.($volume ? 'حجمی' : (int)$plan->plan_key.' ماهه · '.$gb.' گیگابایت');
            $catalog[$plan->id] = [
                'id'=>(int)$plan->id, 'service'=>$plan->service_type, 'service_label'=>SubscriptionServiceType::label($plan->service_type),
                'title'=>$title, 'key'=>$plan->plan_key, 'group'=>(int)$group->id, 'plan'=>(int)$plan->plan_id,
                'min'=>$volume ? max(1,(int)($group->min_traffic_gb ?? 10)) : 0, 'price'=>(int)$price,
            ];
        }
        return $catalog;
    }

    public static function resolve(UserBotSetting $bot, array $slots): array
    {
        Campaigns::require(count($slots)>=3 && count($slots)<=12 && array_is_list($slots), 'تعداد گزینه‌ها باید بین ۳ تا ۱۲ باشد');
        $catalog = null;
        $results = [];
        $sum = 0;
        $prizes = 0;
        foreach ($slots as $slot) {
            $weight = (string)($slot['chance'] ?? '');
            Campaigns::require((bool)preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', $weight) && (float)$weight>0, 'درصد احتمال هر گزینه را وارد کنید');
            $sum += (int)round((float)$weight * 100);
            $type = $slot['type'] ?? '';
            $item = ['type'=>$type,'chance'=>$weight];
            if ($type === 'traffic') {
                $amount = filter_var($slot['amount'] ?? null,FILTER_VALIDATE_INT);
                Campaigns::require(in_array($slot['unit']??'', ['gb','mb'],true) && $amount>0 && $amount<=1048576, 'مقدار ترافیک معتبر نیست');
                $mb = $amount * ($slot['unit']==='gb'?1024:1);
                Campaigns::require($mb<=1048576, 'حداکثر حجم هر جایزه ۱۰۲۴ گیگابایت است');
                $item += ['amount'=>$amount,'unit'=>$slot['unit'],'mb'=>$mb,'label'=>self::traffic($mb)];
                $prizes++;
            } elseif ($type === 'account') {
                $catalog ??= self::catalog($bot);
                $p = $catalog[$slot['tariff']??0] ?? null;
                Campaigns::require($p && $p['service']===($slot['service']??null) && (!isset($slot['plan']) || $p['plan']==$slot['plan']), 'تعرفه اکانت جایزه در دسترس نیست');
                $gb = $p['min'] ? filter_var($slot['gb']??0,FILTER_VALIDATE_INT) : 0;
                Campaigns::require($gb >= $p['min'] && $gb<=10000, 'حجم اکانت را مطابق حداقل تعرفه وارد کنید');
                $item += ['tariff'=>$p['id'],'service'=>$p['service'],'gb'=>$gb,'plan'=>$p['plan'],'key'=>$p['key'],'group'=>$p['group'],
                    'cost'=>$p['price']*max(1,$gb),'label'=>'اکانت '.$p['service_label'].' · '.($gb?$gb.' گیگابایت حجمی':$p['title'])];
                $prizes++;
            } else {
                Campaigns::require($type==='empty','نوع جایزه معتبر نیست');
                $item['label']='بدون جایزه';
            }
            $results[]=$item;
        }
        Campaigns::require($sum===10000 && $prizes>0, 'حداقل یک جایزه و مجموع احتمال دقیقاً ۱۰۰ درصد لازم است');
        return $results;
    }

    public static function traffic(int $mb): string
    {
        return $mb%1024 ? $mb.' مگابایت' : intdiv($mb,1024).' گیگابایت';
    }

    public static function pick(array $slots, int $ticket): int
    {
        foreach ($slots as $index=>$slot) {
            $ticket -= (int)round($slot['chance']*100);
            if ($ticket<=0) return $index;
        }
        throw new \LogicException('Invalid wheel distribution');
    }

    public static function report($query, bool $grouped=false): array
    {
        if ($grouped) $query->select('campaign_id')->groupBy('campaign_id');
        $rows=(clone $query)->selectRaw("count(*) spins, count(distinct player) players,
            sum(case when kind='empty' then 1 else 0 end) blanks,
            sum(case when kind='account' then 1 else 0 end) accounts,
            sum(case when kind='traffic' and account_id is null then 1 else 0 end) waiting,
            sum(case when kind='traffic' and account_id is not null then mb else 0 end) traffic_mb,
            sum(spent) cost, sum(held) held")->get();
        $stats=[];
        foreach ($rows as $row) {
            $key=$row->campaign_id??0;
            $stats[$key]=[];
            foreach ($row as $k=>$v) $stats[$key]['wheel_'.$k]=(int)$v;
        }
        foreach ($query->where('kind','!=','empty')->groupBy('prize')->addSelect('prize')->selectRaw('count(*) wins')->get() as $row) {
            $stats[$row->campaign_id??0]['wheel_prizes'][]=['label'=>$row->prize,'wins'=>(int)$row->wins];
        }
        return $grouped ? $stats : ($stats[0]??[]);
    }
}
