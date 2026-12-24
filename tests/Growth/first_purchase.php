<?php

use App\Http\Controllers\Api\GrowthController;
use App\Services\Growth\{FirstPurchase, Campaigns};
use App\Services\UserBot\{UserBotOffers, UserBotOfferChanged};
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

(function () use ($root, $app, $b, $s, $f, $purchase) {
    DB::beginTransaction();
    try {
        $migration = require $root.'/database/migrations/2026_12_24_000002_first_purchase_discount.php';
        $migration->up();
        DB::statement('create table user_bot_offers (id integer primary key, setting_id integer, mode, kind, percent integer, code, scope, plan_keys, capacity integer, buyer_limit, starts_at, ends_at)');
        $req = Request::create('/growth');
        $req->setUserResolver(fn()=>(object)['role'=>2,'email'=>'owner@test']);
        $app->instance('request', $req);
        $ctrl = new GrowthController;
        $prices = new UserBotOffers;
        $cfg = ['kind'=>'first_purchase','percent'=>20,'tariff_scope'=>'selected','plan_keys'=>['1_volume_gig'],
            'starts_at'=>now('Asia/Tehran')->subDay()->format('Y-m-d H:i'),
            'ends_at'=>now('Asia/Tehran')->addDays(2)->format('Y-m-d H:i')];
        $req->replace(['plan_keys'=>['invalid']]+$cfg);
        blocked(fn()=>$ctrl->save($req),422,'first purchase rejects unrelated plans');
        foreach ([0,100,2.5] as $invalid) {
            $req->replace(['percent'=>$invalid]+$cfg);
            try {
                $ctrl->save($req);
                check(false, 'invalid discount');
            } catch (Illuminate\Validation\ValidationException $e) {
                check(isset($e->errors()['percent']), 'first purchase rejects '.$invalid);
            }
        }
        $req->replace($cfg);
        $ctrl->save($req);
        $ctrl->save($req);
        $result=$ctrl->index($req);
        $draft=$result['items'][0];
        $id=$draft['id'];
        $quote=fn($session,$type='buy_account',$code=null)=>$prices->quote($b,$session,'1_volume_gig',30,$code,$type);
        check($draft['title']===FirstPurchase::TITLE && $quote($f)['amount']===150000,'first purchase starts paused');
        $toggle=['active'=>true,'revision'=>1,'version'=>$result['version']];
        $req->replace($toggle);
        $ctrl->toggle($req,$id);
        blocked(fn()=>$ctrl->toggle($req,$id-1),422,'no overlapping first purchase events per bot');
        check(!Campaigns::live($b)->contains('id',$id),'first purchase separated from gifts');
        check($quote($s)['amount']===150000,'historical paid order disqualifies existing buyer');
        foreach ([['order_type'=>'store'],['order_type'=>'buy_traffic'],['order_type'=>'renew_account'],['plan_key'=>'2_test'],
            ['status'=>'failed'],['amount'=>0],['status'=>'rejected'],['status'=>'expired'],['setting_id'=>5],
            ['payload'=>'{"refunded":true}'],['payload'=>'{"reservation_cancelled":true}']] as $other) {
            DB::table('user_bot_orders')->insert($other+['session_id'=>$f->id]+$purchase);
        }
        check($quote($f)['amount']===120000,'first purchase excludes shop, traffic, other bots, renewals, tests, free and invalid orders');
        check($quote($f,'renew_account')['amount']===150000 && $quote($f,'store')['amount']===150000,'renewal and shop never discounted');
        check(!FirstPurchase::applies($draft['rules'],'other'),'plan allowlist is enforced');
        $offer=['setting_id'=>1,'mode'=>'active','kind'=>'percent','scope'=>'all','capacity'=>10,'starts_at'=>now()->subDay(),'ends_at'=>now()->addDay()];
        DB::table('user_bot_offers')->insert(['percent'=>10]+$offer);
        foreach ([10,20] as $pct) {
            DB::table('user_bot_offers')->insert(['percent'=>$pct,'code'=>'SAVE'.$pct]+$offer);
            check(!$quote($f)['has_code'],'skip code prompt when code cannot improve first purchase '.$pct);
        }
        DB::table('user_bot_offers')->insert(['percent'=>30,'code'=>'SAVE30']+$offer);
        check($quote($f)['has_code'],'show code prompt when a stronger code is available');
        $best=$quote($f,'buy_account','SAVE30');
        check($best['uses_code'] && $best['amount']===105000 && !isset($best['first_campaign_id']),'stronger code wins without stacking');
        $q=$quote($f);
        check(!$q['id'] && $q['first_campaign_id']===$id && $q['amount']===120000,'first purchase beats smaller festival');
        $data=['order_type'=>'buy_account','selected_plan'=>['plan_key'=>'1_volume_gig'],'traffic_gb'=>30,'amount'=>120000,'offer_quote'=>$q];
        $confirm=fn()=>$prices->confirm($b,$f,$data);
        $confirmed=$confirm();
        check(!isset($confirmed['offer_id']) && $confirmed['payload']['first_purchase']['discount']===30000,'snapshot and referral eligibility');
        check(\App\Services\UserBot\BotOrderMessages::discountLine($confirmed['payload'])==='🎁 تخفیف اولین خرید: <b>۲۰٪</b>','first purchase receipt uses original percentage');
        $pending=DB::table('user_bot_orders')->insertGetId(['session_id'=>$f->id,'status'=>'card_waiting_payment','offer_receipt_deadline'=>now()->addMinutes(30),
            'amount'=>120000,'payment_confirmed_at'=>null,'payload'=>json_encode($confirmed['payload'])]+$confirmed+$purchase);
        try {
            $confirm();
            check(false,'replayed discount');
        } catch (UserBotOfferChanged $e) {
            check(true,'second order rejected while first is reserved');
        }
        $row=DB::table('user_bot_orders')->where('id',$pending);
        $range=['kind'=>'first_purchase','from'=>now('Asia/Tehran')->subDay()->toDateString(),'to'=>now('Asia/Tehran')->addDay()->toDateString()];
        $req->replace($range);
        $report=fn()=>$ctrl->partnerReport($req)['stats'];
        check($report()['first_pending']===1 && !$report()['first_net'],'open payment is not revenue');
        $row->update(['offer_receipt_deadline'=>now()->subMinute()]);
        check($quote($f)['amount']===120000 && !$report()['first_pending'],'expired manual payment releases discount');
        $row->update(['status'=>'crypto_pending','crypto_expires_at'=>now()->addMinutes(30)]);
        check(!isset($quote($f)['first_campaign_id']),'pending crypto locks first purchase');
        $row->update(['status'=>'expired']);
        check($quote($f)['amount']===120000,'expired crypto releases discount');
        $row->update(['status'=>'done','payment_confirmed_at'=>now()]);
        $paid=$report();
        check($paid['first_sales']===1 && $paid['first_net']===120000 && $paid['first_gross']===150000 && $paid['first_discount']===30000 && !$paid['first_pending'],'first purchase report uses actual order prices');
        $req->replace(['kind'=>'all']+$range);
        check($report()['first_sales']===1,'combined report includes first purchases');
        check($ctrl->index($req)['items'][0]['locked'] && !isset($quote($f)['first_campaign_id']),'paid checkout consumes discount');
        $row->update(['session_id'=>null,'payload'=>json_encode(['telegram_chat_id'=>(int)$f->telegram_chat_id])]);
        check(!isset($quote($f)['first_campaign_id']),'history survives removed session');
        $req->replace(['revision'=>2]);
        blocked(fn()=>$ctrl->remove($req,$id),422,'active first purchase with orders is protected');
        $req->replace(['active'=>false,'revision'=>2]+$toggle);
        $ctrl->toggle($req,$id);
        $req->replace(['revision'=>3]);
        $ctrl->remove($req,$id);
        $req->replace($range);
        check($report()===$paid,'archived first purchase history retained');
        $req->replace($toggle);
        $ctrl->toggle($req,$id-1);
        check(!isset($quote($f)['first_campaign_id']),'new campaign does not reset first purchase');
        $migration->down();
        check(!FirstPurchase::ready(),'first purchase migration rollback');
    } finally {
        DB::rollBack();
    }
})();
