<?php

namespace App\Services\Growth;

final class GiftPurchase
{
    public static function assess(object $gift,object $owner,int $income,float $size,string $service): ?array
    {
        $snap=json_decode($gift->snapshot,true);
        $r=$snap['rules'];
        if (empty($snap['multi']) && $r['service']!==$service) return null;
        $dns=$service==='smartdns';
        if ($income<=0 || (!$dns && $size<$r['minimum'])) return null;
        $commission=(int)$owner->role===1 || !$owner->referred_by_id ? 0 : (int)floor($income*($owner->ref_commission_rate??0)/100);
        if (isset($snap['panel_rate'])) {
            // New purchases are qualified by the advertised conditions only.
            return ['revenue'=>$income,'commission'=>$commission,'base_cost'=>0];
        }
        // Keep the terms of invitations already issued under the older model.
        $base=$dns?$r['dns_sale_cost']:(int)ceil($size*$snap['costs']['gb']);
        $gross=$income-$base-$commission;
        if ($gross<$snap['costs']['minimum_profit'] ||
            ($gross-$snap['amounts']['max']+$gift->partner_cost)*100<$income*$snap['costs']['margin']) return null;
        return ['revenue'=>$income,'commission'=>$commission,'base_cost'=>$base];
    }
}
