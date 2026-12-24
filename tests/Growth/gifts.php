<?php

// Standalone, isolated SQLite integration check. Run with php tests/Growth/gifts.php
use Illuminate\Database\Capsule\Manager;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\{Facade, DB};
use App\Services\Growth\{Gifts,GiftSettlement,Campaigns};
use App\Models\{UserBotSetting,UserBotSession};
use App\Http\Controllers\Api\GrowthController;

$root=dirname(__DIR__,2);
$loader=require getenv('GROWTH_TEST_AUTOLOAD') ?: $root.'/vendor/autoload.php';
$loader->addPsr4('App\\',$root.'/app');
$app=new class extends Container {
    public function environment(...$env) { return false; }
    public string $project='/www/wwwroot/panel-speedbox';
    public function basePath(string $path=''): string {
        return $this->project.($path===''?'':'/'.$path);
    }
    public function abort($code,$message='',$headers=[]) {
        throw new Symfony\Component\HttpKernel\Exception\HttpException($code,$message);
    }
};
function blocked($fn,$status,$label){
    try { $fn(); } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        check($e->getStatusCode()===$status,$label);
        return;
    }
    check(false,$label);
}
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config',new Illuminate\Config\Repository(['app'=>['key'=>'test-only']]));
$app->instance('app',$app);
$app->instance('log',new class {
    public function warning($message,$data) { throw new RuntimeException($message.json_encode($data)); }
});
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Http::fake(['*'=>Illuminate\Support\Facades\Http::response(['ok'=>true,'result'=>['message_id'=>123]])]);
$db=new Manager($app);
$db->addConnection(['driver'=>'sqlite','database'=>':memory:']);
$db->setAsGlobal();
$db->setEventDispatcher(new Illuminate\Events\Dispatcher($app));
$db->bootEloquent();
$db->getConnection()->setTransactionManager(new Illuminate\Database\DatabaseTransactionsManager);
$app->instance('db',$db->getDatabaseManager());
$app->instance('db.schema',$db->schema());
$app->instance('cache',new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore));
$app['cache']->put('speedbox:setting:v2:subscribe_url',['value'=>'https://example.test']);
$app->instance('hash',new Illuminate\Hashing\BcryptHasher(['rounds'=>4]));
$app->instance(Illuminate\Contracts\Auth\Factory::class,new class implements Illuminate\Contracts\Auth\Factory {function guard($name=null){} function shouldUse($name){} function user(){return null;}});
function check($condition,$label){
    if (!$condition) throw new RuntimeException($label);
    echo "PASS $label\n";
}
function denied($fn,$label){
    try { $fn(); } catch (DomainException $e) {check(true,$label);return;}
    check(false,$label);
}
foreach ([
    'panel_user_tariff_prices'=>'panel_user_id integer, tariff_group_id integer, plan_key, price integer',
    'panel_users'=>'enable_personalized_price integer, email,code, role, name, banned, partner_plan_type, credit integer, referred_by_id, ref_commission_rate, partner_code_locked',
    'panel_plan'=>'default_price, plan_key, tariff_group_id integer, v2_plan_id integer, enable integer, device_limit',
    'panel_tariff_groups'=>'name, group_type, enable integer, is_default integer',
    'user_bot_plans'=>'setting_id integer, plan_key, price integer, is_enabled integer, title',
    'user_bot_settings'=>'activation_state, bot_username, owner_id integer, owner_type, bot_token, is_enabled, active_users_only, owner_telegram_chat_id',
    'user_bot_sessions'=>'setting_id integer, telegram_user_id text, telegram_chat_id text, is_logged_in,account_email,account_sub_link,account_snapshot,state,state_data,created_at,updated_at',
    'user_bot_accounts'=>'session_id integer, user_id integer, account_sub_link, alias',
    'user_bot_orders'=>'setting_id integer, session_id integer, order_type, status, plan_key, payment_confirmed_at, amount integer, target_user_id integer, account_email, requested_email, offer_id, approved_at, created_at, updated_at, payload, traffic_gb, card_sms_expires_at, offer_receipt_deadline, crypto_expires_at',
    'panel_transactions'=>'status,type,reference_type,reference_id,actor,performed_by_id,performed_by_role,meta,created_at,updated_at,quantity,amount integer,balance_before,balance_after,direction,currency,panel_user_id integer,plan_key_after,plan_key_before,idempotency_key',
    'v2_plan'=>'service_type,capacity_limit,transfer_enable,device_limit,reset_traffic_method',
    'v2_user'=>'email,password,uuid,token,plan_id,account_plan_name,account_group_type,account_tariff_group_id,account_plan_key,u,d,t,transfer_enable,device_limit,speed_limit,group_id,banned,remind_traffic,remind_expire,expired_at,created_at,updated_at,account_reset_traffic_method,next_reset_at,last_reset_at,reset_count,service_type,wireguard_instance_id',
    'speedbox_subscription_reservations'=>'reserved_user_id integer, user_id integer, bot_order_id integer, state, snapshot, trigger_on_quota'
] as $t=>$columns) DB::statement("create table $t (id integer primary key autoincrement,$columns)");
$migration=require $root.'/database/migrations/2026_12_16_000001_growth_gifts.php';
$migration->up();
$upgrade=require $root.'/database/migrations/2026_12_16_000005_bot_growth.php';
DB::table('growth_campaigns')->insert(['id'=>99,'title'=>'legacy','active'=>1,'rules'=>'{}','starts'=>1,'ends'=>2]);
$upgrade->up();
$contests=require $root."/database/migrations/2026_12_18_000002_friend_contests.php"; $contests->up();
$extraMigrations=[]; foreach(glob($root."/database/migrations/2026_12_18_00000[345]*.php") as $file){ $migrationStep=require $file; $migrationStep->up(); $extraMigrations[]=$migrationStep; }
check(!DB::table('growth_campaigns')->find(99)->active,'legacy campaign archived');
DB::table('growth_campaigns')->delete();
DB::table('growth_settings')->update(['costs'=>json_encode(['hold'=>0]+Campaigns::costs())]);
DB::table('panel_users')->insert(['id'=>1,'email'=>'owner@test','code'=>'speed','role'=>2,'banned'=>0,'partner_plan_type'=>'both','credit'=>50000,'name'=>'A','referred_by_id'=>2,'ref_commission_rate'=>10]);
DB::table('user_bot_settings')->insert(['id'=>1,'bot_username'=>'speedbot','activation_state'=>'activated','owner_type'=>'partner','owner_id'=>1,'bot_token'=>'test','is_enabled'=>1,'active_users_only'=>0]);
DB::table('panel_tariff_groups')->insert(['id'=>1,'name'=>'A','enable'=>1,'is_default'=>1,'group_type'=>'volume']);
DB::table('panel_plan')->insert(['default_price'=>3000,'id'=>1,'plan_key'=>'volume_gig','tariff_group_id'=>1,'v2_plan_id'=>1,'enable'=>1]);
DB::table('v2_plan')->insert(['id'=>1,'service_type'=>'v2ray','transfer_enable'=>50,'device_limit'=>4]);
DB::table('user_bot_plans')->insert(['id'=>1,'setting_id'=>1,'plan_key'=>'1_volume_gig','price'=>5000,'is_enabled'=>1,'title'=>'test volume']);
foreach ([1,2,3] as $i) DB::table('user_bot_sessions')->insert(['id'=>$i,'setting_id'=>1,'telegram_user_id'=>100+$i,'telegram_chat_id'=>100+$i,'is_logged_in'=>$i===1?1:0]);
DB::table('v2_user')->insert(['id'=>1,'email'=>'a@speed.com','token'=>str_repeat('a',32),'plan_id'=>1,'transfer_enable'=>30*Campaigns::GB,'u'=>0,'d'=>0,'service_type'=>'v2ray','account_reset_traffic_method'=>2]);
DB::table('user_bot_accounts')->insert(['session_id'=>1,'user_id'=>1,'account_sub_link'=>'https://example.test/s/'.str_repeat('a',32)]);
$purchase=['setting_id'=>1,'session_id'=>1,'order_type'=>'buy_account','status'=>'done','payment_confirmed_at'=>now(),'approved_at'=>now(),'created_at'=>now(),'amount'=>150000,'target_user_id'=>1,'plan_key'=>'1_volume_gig','traffic_gb'=>30];
DB::table('user_bot_orders')->insert($purchase);
$rules=['service'=>'v2ray','plans'=>[1],'count'=>2,'direct'=>true,'all_partners'=>true,'percent'=>50,'cap'=>6,'reward'=>2,'dns_reward'=>2,'hours'=>24,'mb'=>512,'link_hours'=>72,'days'=>7,'hold'=>0,'minimum'=>30];
DB::table('growth_campaigns')->insert(['id'=>1,'setting_id'=>1,'owner_id'=>1,'title'=>'Test','rules'=>json_encode($rules),'starts'=>time()-60,'ends'=>time()+86400]);
$b=UserBotSetting::find(1);
$s=UserBotSession::find(1);
$f=UserBotSession::find(2);
$g=new Gifts;
$run=new GiftSettlement;
denied(fn()=>$g->issue($b,$s,1,1,'1'),'inactive');
DB::table('growth_campaigns')->update(['active'=>1]);
$other=clone $b;$other->id=2;
check(Campaigns::live($other)->isEmpty(),'unrelated bot has no campaigns');
$app->instance(Illuminate\Cache\RateLimiter::class,new Illuminate\Cache\RateLimiter($app['cache']));
$telegram=new class('test') extends App\Services\UserBot\UserBotTelegram {
    public array $out=[];
    public array $calls=[];
    public bool $failDelete=false;
    public function deleteMessage(string|int $chatId,string|int $messageId): void {
        $this->calls[]='delete:'.$messageId;
        if ($this->failDelete) throw new RuntimeException('delete failed');
    }
    public function editMessageReplyMarkup(string|int $chatId,string|int $messageId): void {
        $this->calls[]='clear:'.$messageId;
    }
    public function wheelAnimation(string $chat): void {
        $this->calls[]='animate';
    }
    public function sendMessage(string|int $chatId,string $text,?array $keyboard=null,bool $protectContent=false): array {
        $this->calls[]='send';
        return $this->out=[$text,$keyboard];
    }
    public function sendAccount(string|int $chatId,?object $account,string $url,string $text,?array $keyboard,bool $partner=false,bool $profiles=true): array {
        return $this->out=[$text,$keyboard,$chatId,$url];
    }
    public function answerCallbackQuery(string $callbackQueryId,string $text='',bool $showAlert=false): void {}
};
require __DIR__.'/wheel.php';
require __DIR__.'/first_purchase.php';
$handler=new App\Services\Growth\GiftBot;
$backTo=function($action)use($telegram){
    $rows=$telegram->out[1]['inline_keyboard'];
    $last=end($rows)[0];
    return $last['text']==='⬅️ بازگشت' && $last['callback_data']==='gift:'.$action
        && collect($rows)->every(fn($row)=>strlen($row[0]['callback_data']??'')<=64);
};
$home=function()use($s,$b){
    return (new App\Services\UserBot\BotAccounts($b,$s))->home()['keyboard'];
};
$inactive=clone $b;
$inactive->activation_state='webhook_ready';
check(!Campaigns::available($inactive),'inactive bot blocked');
$inactive->activation_state='activated';
$inactive->active_users_only=true;
check(!Campaigns::available($inactive),'guest access required');
$handler->handle($telegram,$b,$s,$handler::MENU,null);
check($telegram->out[1]['inline_keyboard'][0][0]['callback_data']==='gift:new:1','bot gift menu');
check(str_contains($telegram->out[0],'حجم هدیه') && !str_contains($telegram->out[0],'باقی‌مانده') &&
    $telegram->out[1]['inline_keyboard'][0][0]['text']==='🎁 دریافت لینک هدیه برای دوستان','consistent invitation labels');
check(str_contains($telegram->out[0],'سرویس‌های ترافیکی') && $backTo('home') && in_array([$handler::MENU],$home()),'single campaign returns home');
DB::beginTransaction();
DB::table('growth_campaigns')->insert(['id'=>2,'setting_id'=>1,'owner_id'=>1,'title'=>'Second','active'=>1,'rules'=>json_encode($rules),'starts'=>time()-60,'ends'=>time()+86400]);
$handler->handle($telegram,$b,$s,$handler::MENU,null);
check($backTo('home') && str_contains($telegram->out[0],'رویداد موردنظر'),'campaign list returns home');
$handler->handle($telegram,$b,$s,'gift:show:2','show');
check($backTo('menu'),'multiple campaigns return to list');
$handler->handle($telegram,$b,$s,'gift:history:0:show:2','history');
check($backTo('show:2'),'history remembers selected campaign');
DB::rollBack();
$handler->handle($telegram,$b,$s,'gift:new:1','new');
check($telegram->out[1]['inline_keyboard'][0][0]['callback_data']==='gift:issue:1:v2ray','choose service instead of account');
check($backTo('show:1'),'service picker returns to campaign');
denied(fn()=>$g->issue($b,$s,1,'wireguard','wrong-service'),'unowned service');
$telegram->calls=[];
$handler->handle($telegram,$b,$s,'gift:terms:1','terms',407);
check($telegram->calls===['send','delete:407'],'gift terms replaces only its previous prompt');
check($backTo('show:1') && str_contains($telegram->out[0],'این پاداش به اکانت شما اضافه خواهد شد.')
    && str_contains($telegram->out[0],'پس از فعال‌سازی هدیه، اکانت جدید بخرد')
    && str_contains($telegram->out[0],'۳۰ گیگابایت') && str_contains($telegram->out[0],'طرح رزرو'),'approved terms and minimum');
foreach (['test volume','تعرفه‌های مشمول','جشنواره','خرید ترافیک','سازگار','محدودیت زمانی','پاداش بر'] as $removed) {
    check(!str_contains($telegram->out[0],$removed),'terms omit '.$removed);
}
$link=$g->issue($b,$s,1,'v2ray','1');
$handler->handle($telegram,$b,$s,'gift:issue:1:v2ray','1');
check(str_contains($telegram->out[0],'۷۲ ساعت') && str_contains($telegram->out[0],$link) && str_contains($telegram->out[0],'یک بار'),'one-use link and activation window');
check($backTo('new:1'),'link returns to service picker');
$handler->handle($telegram,$b,$s,$telegram->out[1]['inline_keyboard'][1][0]['callback_data'],'history');
check($backTo('link:1'),'link history returns to existing invitation');
$handler->handle($telegram,$b,$s,'gift:link:1','restore');
check(str_contains($telegram->out[0],$link) && DB::table('growth_gifts')->count()===1,'restored link never issues twice');
$handler->handle($telegram,$b,$f,'gift:link:1','restore');
check(!str_contains($telegram->out[0],$link) && $backTo('home'),'other session cannot restore link');
check(!str_contains($link,str_repeat('a',32)) && str_starts_with($link,'https://t.me/speedbot?start=g_'),'opaque seller link');
check($link===$g->issue($b,$s,1,1,'1') && DB::table('panel_users')->value('credit')===50000 && !DB::table('panel_transactions')->exists(),'no link hold');
$token=explode('g_',$link)[1];
denied(fn()=>$g->activate($b,$s,$token),'self invitation');
$wrong=clone $b;$wrong->id=3;
denied(fn()=>$g->activate($wrong,$f,$token),'wrong seller');
$handler->handle($telegram,$b,$f,'/start g_'.$token,null);
check($telegram->out[1]['inline_keyboard'][0][0]['callback_data']==='gift:use:'.$token && DB::table('v2_user')->count()===1,'preview does not consume');
DB::beginTransaction();
DB::table('panel_users')->where('id',1)->update(['credit'=>0]);
denied(fn()=>$g->activate($b,$f,$token),'insufficient activation funds');
check($backTo('home'),'gift preview returns home');
$handler->handle($telegram,$b,$f,'gift:use:'.$token,'without-funds');
check($backTo('preview:'.$token) && str_contains($telegram->out[0],'با پشتیبانی تماس بگیرید')
    && !str_contains($telegram->out[0],'فروشنده') && !str_contains($telegram->out[0],'اعتبار'),'no financial disclosure');
$handler->handle($telegram,$b,$f,'gift:preview:'.$token,'return');
check($backTo('home') && str_contains($telegram->out[0],'یک هدیه برای شما داریم'),'error back previews safely');
check(!DB::table('growth_gifts')->find(1)->recipient_key && DB::table('v2_user')->count()===1,'activation rollback');
DB::rollBack();
DB::beginTransaction();
$prior=json_decode(DB::table('growth_gifts')->find(1)->snapshot,true);
unset($prior['pay_as_used']);
$prior['rules']+=['days'=>7,'hold'=>7];
DB::table('growth_gifts')->where('id',1)->update(['snapshot'=>json_encode($prior),'reserved'=>7500,'partner_cost'=>7500]);
Gifts::wallet(1,1,-7500);
$g->activate($b,$f,$token);
check(DB::table('panel_users')->value('credit')===42500 && DB::table('growth_gifts')->find(1)->deadline>time(),'old hold honoured without second debit');
DB::rollBack();
$u=$g->activate($b,$f,$token);
$receipt=DB::table('panel_transactions')->where('type','gift_trial')->first();
check($receipt->currency==='IRT' && $receipt->direction==='debit' && $receipt->amount===1500
    && json_decode($receipt->meta)->campaign_title===DB::table('growth_campaigns')->find(1)->title,'gift transaction details');
check($u->transfer_enable==512*1048576 && $u->expired_at-$u->created_at===86400 && $u->device_limit===1,'limited trial');
check($u->id===$g->activate($b,$f,$token)->id,'repeat activation');
denied(fn()=>$g->activate($b,UserBotSession::find(3),$token),'consumed link');
check(DB::table('user_bot_accounts')->where(['session_id'=>2,'user_id'=>$u->id])->count()===1
    && $f->fresh()->account_snapshot['id']===$u->id,'gift saved and selected exactly once');
$handler->handle($telegram,$b,$f,'gift:use:'.$token,'activate');
check(str_contains($telegram->out[0],'هدیه شما فعال شد') && str_contains($telegram->out[0],'۵۱۲ مگابایت')
    && str_contains($telegram->out[3],$u->token) && in_array(['👥 اکانت‌های من'],$telegram->out[1]['keyboard']),'gift delivery and normal account menu');
check($u->account_plan_name==='هدیه به دوستان' && str_contains($telegram->out[0],'هدیه به دوستان'),'consistent trial title');
$oldTrial=clone $u;
$oldTrial->account_plan_name='هدیه دوستان';
check(str_contains(App\Services\BotAccountMessages::information($oldTrial,null,'۱ روز',null),'هدیه به دوستان'),'legacy trial display');
check(str_contains(app(App\Services\UserBot\UserBotAccountResolver::class)->accountInfoText($f->fresh()->account_snapshot,null),'هدیه به دوستان'),'tariff group cannot override gift title');
$demoGift=DB::table('growth_gifts')->find(1);
check(!App\Services\Growth\GiftPurchase::assess($demoGift,DB::table('panel_users')->find(1),90000,29,'v2ray'),'below minimum');
DB::table('v2_user')->where('id',$u->id)->update(['token'=>'reissued']);
denied(fn()=>$g->activate($b,$f,$token),'revoked trial token');
$two=explode('g_',$g->issue($b,$s,1,1,'2'))[1];
denied(fn()=>$g->activate($b,$f,$two),'repeat trial');
DB::beginTransaction();
check($g->issue($b,$s,1,1,'3')!==$link && DB::table('growth_gifts')->count()===3,'no per-user invitation cap');
for ($n=4;$n<=9;$n++) $g->issue($b,$s,1,1,(string)$n);
$handler->handle($telegram,$b,$s,'gift:history:0:show:1','list');
$next=$telegram->out[1]['inline_keyboard'][0][0]['callback_data'];
check($next==='gift:history:1:show:1' && $backTo('show:1'),'pagination preserves origin');
$handler->handle($telegram,$b,$s,$next,'next');
check($telegram->out[1]['inline_keyboard'][0][0]['callback_data']==='gift:history:0:show:1'
    && $backTo('show:1') && str_contains($telegram->out[0],'دعوت ۱'),'previous page and back are independent');
DB::rollBack();
DB::table('growth_gifts')->where('id',2)->update(['expires'=>1,'next_check'=>1]);
DB::table('growth_campaigns')->update(['active'=>0]);
$run->run();
check(DB::table('panel_users')->value('credit')===48500 && DB::table('panel_transactions')->where('type','gift_trial')->count()===1 && DB::table('growth_gifts')->find(1)->deadline===null,'only activation costs money');
check(!in_array([$handler::MENU],$home()) && !in_array([$handler::HISTORY],$home()),'inactive campaign with no open reward is hidden');
$tx=DB::table('panel_transactions')->insertGetId(['status'=>'success','amount'=>90000,'panel_user_id'=>1]);
DB::table('v2_user')->insert(['id'=>3,'email'=>'b@speed.com','service_type'=>'v2ray','account_plan_key'=>'volume_gig','account_tariff_group_id'=>1,'plan_id'=>1,'transfer_enable'=>30*Campaigns::GB]);
$purchase['session_id']=2;
$purchase['target_user_id']=3;
$purchase['payload']=json_encode(['transaction_id'=>$tx]);
$purchase['status']='pending';
DB::table('user_bot_orders')->insert($purchase);
$step=function()use($run){
    DB::table('growth_gifts')->where('id',1)->update(['next_check'=>time(),'notified'=>1]);
    $run->run();
    return DB::table('growth_gifts')->find(1);
};
check($step()->state==='trial','payment without delivery');
DB::beginTransaction();
DB::table('user_bot_orders')->where('id',2)->update(['status'=>'done']);
$run->purchased(1,2);
$run->purchased(1,2);
$run->run();
check(DB::table('growth_gifts')->find(1)->state==='claimed' && DB::table('panel_transactions')->where('type','gift_reward')->count()===1
    && DB::table('v2_user')->find(1)->transfer_enable===32*Campaigns::GB,'new account sale grants and debits exactly once');
DB::rollBack();
DB::table('user_bot_orders')->where('id',2)->update(['status'=>'done']);
DB::beginTransaction();
DB::table('panel_users')->where('id',1)->update(['credit'=>10]);
$run->purchased(1,2);
check(DB::table('growth_gifts')->find(1)->state==='pending' && DB::table('panel_users')->value('credit')===10,'insufficient credit retains entitlement');
check(in_array([$handler::HISTORY],$home()) && !in_array([$handler::MENU],$home()),'pending reward retains history only');
DB::table('panel_users')->where('id',1)->update(['credit'=>9000]);
check($step()->state==='claimed' && DB::table('panel_users')->value('credit')===3000,'retry after top up');
DB::rollBack();
DB::beginTransaction();
DB::table('v2_user')->where('id',1)->update(['expired_at'=>1]);
$run->purchased(1,2);
$waiting=DB::table('growth_gifts')->find(1);
check($waiting->state==='ready' && $waiting->claim_by===null && json_decode($waiting->snapshot)->awaiting_account,'no account retains reward without deadline');
$run->notify($waiting,$telegram);
check(str_contains($telegram->out[0],'پس از فعال شدن اکانت شما') && !str_contains($telegram->out[0],'سازگار'),'waiting notice');
check(in_array([$handler::HISTORY],$home()) && !in_array([$handler::MENU],$home()),'ready during pause retains only history');
DB::beginTransaction();
DB::table('user_bot_accounts')->where('session_id',1)->delete();
check(in_array([$handler::HISTORY],(new App\Services\UserBot\BotAccounts($b,$s->fresh()))->home()['keyboard']),'sender retains access after unlinking last account');
check(!in_array([$handler::HISTORY],(new App\Services\UserBot\BotAccounts($b,UserBotSession::find(3)))->home()['keyboard']),'unrelated guest has no history');
DB::rollBack();
$handler->handle($telegram,$b,$s,$handler::HISTORY,null);
check(str_contains($telegram->out[0],'پاداش در انتظار فعال‌سازی اکانت شما') && $backTo('home')
    && count($telegram->out[1]['inline_keyboard'])===1,'waiting on sender never shows claim');
$handler->handle($telegram,$b,$s,'gift:pick:1','stale');
check(str_contains($telegram->out[0],'فعال شدن اکانت شما') && $backTo('history:0:home'),'stale selection explains whose account');
DB::table('v2_user')->where('id',1)->update(['expired_at'=>time()+90000]);
check($step()->state==='claimed' && DB::table('v2_user')->find(1)->transfer_enable===32*Campaigns::GB,'automatic grant when account returns');
check(!in_array([$handler::HISTORY],$home()),'automatic claim removes temporary history');
DB::rollBack();
foreach (['reset'=>'بازنشانی حجم اکانت شما','reservation'=>'طرح رزرو شما','order'=>'تعیین تکلیف سفارش شما'] as $why=>$description) {
    DB::beginTransaction();
    if ($why==='reset') DB::table('v2_user')->where('id',1)->update(['account_group_type'=>'time','account_reset_traffic_method'=>1,'next_reset_at'=>time()+1800]);
    if ($why==='reservation') DB::table('speedbox_subscription_reservations')->insert(['reserved_user_id'=>1,'user_id'=>1,'state'=>'reserved',
        'snapshot'=>json_encode(['title'=>'next','duration_days'=>30,'update'=>['account_reset_traffic_method'=>2,'transfer_enable'=>1000]])]);
    if ($why==='order') DB::table('user_bot_orders')->insert(['account_email'=>'a@speed.com','order_type'=>'renew_account','status'=>'pending']);
    $run->purchased(1,2);
    $pending=DB::table('growth_gifts')->find(1);
    [$text,$buttons]=$handler::notification($pending);
    check($pending->state==='ready' && str_contains($text,$description) && count($buttons)===1,$why.' notice distinguishes active account');
    $handler->handle($telegram,$b,$s,$handler::HISTORY,null);
    check(str_contains($telegram->out[0],$description) && count($telegram->out[1]['inline_keyboard'])===1,$why.' hides action');
    DB::rollBack();
}
foreach (['festival'=>['offer_id'=>1],'traffic'=>['order_type'=>'buy_traffic'],'other renewal'=>['order_type'=>'renew_account']] as $reason=>$change) {
    DB::beginTransaction();
    DB::table('user_bot_orders')->where('id',2)->update($change);
    $run->purchased(1,2);
    check(DB::table('growth_gifts')->find(1)->state==='excluded' && DB::table('panel_users')->value('credit')===48500,$reason.' excluded');
    $handler->handle($telegram,$b,$s,$handler::HISTORY,null);
    check(str_contains($telegram->out[0],'خرید مشمول پاداش نبود') && !str_contains($telegram->out[0],'دعوت لغو شد'),$reason.' user label');
    DB::rollBack();
}
DB::beginTransaction();
DB::table('user_bot_orders')->where('id',2)->update(['offer_id'=>1,'payload'=>json_encode(['refunded'=>true])]);
$run->purchased(1,2);
check(DB::table('growth_gifts')->find(1)->state==='void','refund takes precedence over promotion');
DB::rollBack();
DB::beginTransaction();
$paid=['account_tariff_group_id'=>1,'plan_id'=>1,'account_plan_key'=>'volume_gig','transfer_enable'=>30*Campaigns::GB];
DB::table('user_bot_orders')->where('id',2)->update(['order_type'=>'renew_account','target_user_id'=>$u->id,
    'payload'=>json_encode(['transaction_id'=>$tx,'reserved'=>true,'subscription_purchase_snapshot'=>['update'=>$paid]])]);
DB::table('speedbox_subscription_reservations')->insert(['bot_order_id'=>2,'user_id'=>$u->id,'state'=>'reserved']);
$run->purchased(1,2);
check(DB::table('growth_gifts')->find(1)->state==='trial' && DB::table('panel_users')->value('credit')===48500,'wait for refundable reservation');
DB::beginTransaction();
DB::table('speedbox_subscription_reservations')->update(['state'=>'cancelled']);
check($step()->state==='void' && DB::table('panel_users')->value('credit')===48500,'cancelled renewal earns nothing');
DB::rollBack();
DB::table('speedbox_subscription_reservations')->update(['state'=>'activated']);
$run->purchased(1,2);
$auto=DB::table('growth_gifts')->find(1);
check($auto->state==='claimed' && $auto->claimed_on==1 && DB::table('panel_users')->value('credit')===42500,'gift renewal rewards exactly one compatible account');
$run->notify($auto,$telegram);
check(str_contains($telegram->out[0],'پاداش معرفی دریافت کردید!') && str_contains($telegram->out[0],'۲ گیگابایت'),'auto notification');
DB::rollBack();
// Two paid accounts for one service must produce one service choice and two reward destinations.
DB::table('v2_user')->insert(['id'=>90,'email'=>'alt@speed.com','token'=>str_repeat('c',32),'plan_id'=>1,'transfer_enable'=>10*Campaigns::GB,'u'=>0,'d'=>0,'service_type'=>'v2ray','account_reset_traffic_method'=>2]);
DB::table('user_bot_accounts')->insert(['session_id'=>1,'user_id'=>90,'account_sub_link'=>'https://example.test/s/'.str_repeat('c',32)]);
DB::table('user_bot_orders')->insert(['session_id'=>1,'target_user_id'=>90,'status'=>'done']+$purchase);
check(count(Gifts::sources($b,$s,Campaigns::plans([],$b)))===1,'duplicate services collapsed');
DB::table('user_bot_orders')->where('id',2)->update(['status'=>'pending']);
DB::beginTransaction();
App\Models\UserBotOrder::find(2)->update(['status'=>'done']);
check(DB::table('growth_gifts')->find(1)->state==='trial','no reward before commit');
DB::commit();
check(DB::table('growth_gifts')->find(1)->state==='ready','order event allocates on commit');
$run->purchased(1,2);
check(DB::table('growth_gifts')->find(1)->state==='ready' && DB::table('panel_users')->value('credit')===42500,'immediate reward during pause, once');
DB::beginTransaction();
DB::table('growth_gifts')->where('id',1)->update(['claim_by'=>1]);
$handler->handle($telegram,$b,$s,$handler::HISTORY,null);
check(str_contains($telegram->out[0],'مهلت دریافت پاداش تمام شد') && count($telegram->out[1]['inline_keyboard'])===1,'expired legacy claim hidden before reconciliation');
check($step()->state==='lapsed' && DB::table('panel_users')->value('credit')===48500,'unused reward refunded');
DB::rollBack();
$row=$step();
check($row->claim_by===null && !json_decode($row->snapshot)->awaiting_account,'choose between linked accounts without a claim deadline');
[$notice,$buttons]=$handler::notification($row);
check(str_contains($notice,'آمادهٔ دریافت') && $buttons[0][1]==='pick:1','multi-account notice opens selection');
check($row->state==='ready' && $row->revenue==90000 && $row->commission==9000,'wholesale basis');
denied(fn()=>$run->claim($b,$f,1,1),'wrong claimant');
DB::table('user_bot_orders')->where('id',2)->update(['status'=>'cancelled']);
denied(fn()=>$run->claim($b,$s,1,1),'cancelled sale');
DB::table('user_bot_orders')->where('id',2)->update(['status'=>'done']);
$handler->handle($telegram,$b,$s,$handler::HISTORY,null);
check($telegram->out[1]['inline_keyboard'][0][0]['callback_data']==='gift:pick:1:0:home','ready claim available in standalone history');
DB::beginTransaction();
DB::table('v2_user')->whereIn('id',[1,90])->update(['expired_at'=>1]);
$handler->handle($telegram,$b,$s,$handler::HISTORY,null);
check(str_contains($telegram->out[0],'فعال‌سازی اکانت شما') && count($telegram->out[1]['inline_keyboard'])===1,'claim hidden immediately if all targets expire between scheduled checks');
DB::rollBack();
$handler->handle($telegram,$b,$s,'gift:pick:1:2:show:1','pick');
check($backTo('history:2:show:1'),'picker retains history page and campaign');
check($telegram->out[1]['inline_keyboard'][0][0]['callback_data']==='gift:claim:1:1','choose reward account');
check($telegram->out[1]['inline_keyboard'][1][0]['callback_data']==='gift:claim:1:90','second compatible destination');
$handler->handle($telegram,$b,$s,'gift:claim:1:1','manual');
check(str_contains($telegram->out[0],'پاداش معرفی دریافت کردید!'),'manual success message');
denied(fn()=>$run->claim($b,$s,1,1),'duplicate award');
check(DB::table('v2_user')->find(1)->transfer_enable===32*Campaigns::GB,'single award');
$req=Illuminate\Http\Request::create('/growth');
$req->setUserResolver(fn()=>(object)['id'=>42,'role'=>2,'email'=>'owner@test']);
$res=(new GrowthController)->index($req);
check(!isset($res['costs']) && !isset($res['items'][0]['stats']['profit']) && $res['items'][0]['stats']['buyers']==1,'partner report privacy');
check($res['items'][0]['stats']['granted']==2 && $res['items'][0]['stats']['partner_spent']==7500,'record actual partner spend');
$ctrl=new GrowthController;
$validator=new Illuminate\Validation\Factory(new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader,'en'));
Illuminate\Http\Request::macro('validate',function($rules)use($validator){return $validator->make($this->all(),$rules)->validate();});
$app->bind('request',fn()=>$req);
$cfg=['kind'=>'friends','starts_at'=>now('Asia/Tehran')->subDay()->format('Y-m-d H:i'),'ends_at'=>now('Asia/Tehran')->addDay()->format('Y-m-d H:i'),
    'owner_id'=>2,'setting_id'=>2,'budget'=>50000]+$rules;
$req->replace(['link_hours'=>11,'minimum'=>0]+$cfg);
$ctrl->save($req);
$new=DB::table('growth_campaigns')->orderByDesc('id')->first();
check(Campaigns::giftRules(Campaigns::rules($new),Campaigns::costs())['minimum']===0 && Campaigns::rules($new)['link_hours']===11,'per-event hours and zero minimum saved');
check(Campaigns::giftRules(['minimum'=>1],Campaigns::costs())['minimum']===30,'legacy event uses existing defaults');
check(!$new->active && $new->owner_id===1 && $new->setting_id===1 && !isset(Campaigns::rules($new)['service']),'bot ownership bound server-side');
$req->replace(['active'=>true,'revision'=>1,'version'=>1]);
$ctrl->toggle($req,$new->id);
check(Campaigns::live($b)->count()===1,'independent activation');
DB::table('panel_users')->insert(['id'=>2,'email'=>'admin@test','code'=>'direct','role'=>1,'banned'=>0,'name'=>'Admin','credit'=>0]);
DB::table('user_bot_settings')->insert(['id'=>2,'bot_username'=>'directbot','activation_state'=>'activated','owner_type'=>'admin','owner_id'=>2,'bot_token'=>'test2','is_enabled'=>1,'active_users_only'=>0]);
$req->setUserResolver(fn()=>(object)['email'=>'admin@test','role'=>1]);
$res=$ctrl->index($req);
check(!$res['items'][0]['own'] && $res['items'][1]['scope']==='partners' && $res['items'][1]['stats']['spent']==7500 && !isset($res['items'][1]['stats']['balance']),'admin identifies partner campaigns without spending caps');
$req->replace(['active'=>false,'revision'=>2,'version'=>1]);
blocked(fn()=>$ctrl->toggle($req,$new->id),409,'admin cannot mutate partner campaign');
$req->replace(['id'=>$new->id,'revision'=>2]+$cfg);
blocked(fn()=>$ctrl->save($req),409,'foreign campaign edit rejected');
$req->replace($cfg);
$ctrl->save($req);
$owned=DB::table('growth_campaigns')->where('owner_id',2)->first();
check($owned && $owned->setting_id==2,'admin creates own campaign');
$req->setUserResolver(fn()=>(object)['email'=>'owner@test','role'=>2]);
check(count($ctrl->index($req)['items'])===2,'seller cannot read other bot data');
blocked(fn()=>$ctrl->costs($req),403,'partner cannot modify rates');
DB::table('user_bot_settings')->where('id',1)->update(['activation_state'=>'webhook_ready']);
blocked(fn()=>$ctrl->index($req),403,'direct page requires initial activation');
DB::table('user_bot_settings')->where('id',1)->update(['activation_state'=>'activated','is_enabled'=>0]);
check(!$ctrl->index($req)['ready'] && !Campaigns::live(UserBotSetting::find(1))->count(),'disabled partner can view but not issue');
DB::table('user_bot_settings')->where('id',1)->update(['is_enabled'=>1]);
$req->setUserResolver(fn()=>(object)['email'=>'admin@test','role'=>1]);
$dates=['special'=>true,'special_start'=>$cfg['starts_at'],'special_end'=>$cfg['ends_at'],'special_rate'=>100];
$req->replace($dates+Campaigns::costs());
$ctrl->costs($req);
$c=Campaigns::costs();
check(!isset($c['special']),'retired support is unavailable');
$credit=DB::table('panel_users')->find(1)->credit;
$g->issue($b,$s,$new->id,1,'special');
$promo=DB::table('growth_gifts')->find(3);
check(Campaigns::charges(json_decode($promo->snapshot,true),'ready')===[7500,0] && !$promo->sponsored && !$promo->partner_cost && DB::table('panel_users')->find(1)->credit===$credit,'retired promotional settings cannot change prices');
check(!isset($c['monthly']) && !isset($c['support']) && !isset($c['ad_gb']) && !isset($c['minimum_profit']),'retired settings removed');
DB::table('growth_gifts')->where('id',3)->update(['expires'=>1,'next_check'=>1]);
$run->run();
check(DB::table('growth_gifts')->find(3)->sponsored===0,'unused sponsorship released');
$req->replace(['special_rate'=>40,'monthly'=>1,'ad_gb'=>1]+$dates+Campaigns::costs());
$ctrl->costs($req);
check(!isset($ctrl->index($req)['support']),'no promotional support controls');
$req->replace(['support'=>100,'special'=>false,'special_start'=>null,'special_end'=>null]+Campaigns::costs());
$ctrl->costs($req);
check(!isset($ctrl->index($req)['support']) && !isset(Campaigns::rules($new)['budget']),'normal support disabled and no campaign budget');
DB::table('panel_users')->where('id',1)->update(['enable_personalized_price'=>1]);
denied(fn()=>$g->issue($b,$s,$new->id,1,'missing'),'missing personalized tariff cannot silently use a default');
DB::table('panel_user_tariff_prices')->insert(['panel_user_id'=>1,'tariff_group_id'=>1,'plan_key'=>'volume_gig','price'=>2400]);
check(Campaigns::estimates($b)['traffic']['price']===2400,'personalized panel quote');
$g->issue($b,$s,$new->id,1,'full');
check(DB::table('panel_users')->find(1)->credit===$credit && DB::table('growth_gifts')->find(4)->sponsored===0,'zero support and personalized price');
check(json_decode(DB::table('growth_gifts')->find(1)->snapshot)->panel_rate->price===3000,'previous quotes are immutable');
DB::table('user_bot_plans')->insert(['id'=>2,'setting_id'=>2,'plan_key'=>'1_volume_gig','price'=>5000,'is_enabled'=>1,'title'=>'direct plan']);
DB::table('user_bot_sessions')->insert(['id'=>4,'setting_id'=>2,'telegram_user_id'=>104,'telegram_chat_id'=>104,'is_logged_in'=>1]);
DB::table('v2_user')->insert(['id'=>4,'email'=>'admin4@direct.com','token'=>str_repeat('d',32),'plan_id'=>1,'transfer_enable'=>30*Campaigns::GB,'u'=>0,'d'=>0,'service_type'=>'v2ray','account_reset_traffic_method'=>2]);
DB::table('user_bot_accounts')->insert(['session_id'=>4,'user_id'=>4,'account_sub_link'=>'https://example.test/s/'.str_repeat('d',32)]);
DB::table('user_bot_orders')->insert(['setting_id'=>2,'session_id'=>4,'target_user_id'=>4,'status'=>'done','payload'=>null]+$purchase);
$req->setUserResolver(fn()=>(object)['email'=>'admin@test','role'=>1]);
$req->replace(['active'=>true,'revision'=>1,'version'=>4]);
$ctrl->toggle($req,$owned->id);
$g->issue(UserBotSetting::find(2),UserBotSession::find(4),$owned->id,4,'direct');
$direct=DB::table('growth_gifts')->find(5);
$summary=$ctrl->index($req)['items'];
check($summary[0]['scope']==='direct' && $summary[1]['scope']==='partners'
    && $summary[0]['stats']['invites']===1 && $summary[1]['stats']['invites']===2,'admin report separates direct and partner invitations');
check($direct && $direct->reserved===0 && !$direct->partner_cost && !$direct->sponsored && DB::table('panel_users')->find(2)->credit===0,'direct bot uses panel estimate without wallet charge');
$demo=DB::table('growth_gifts')->find(1);
$vendor=DB::table('panel_users')->find(1);
check(App\Services\Growth\GiftPurchase::assess($demo,$vendor,90000,0,'smartdns')['base_cost']===0,'cross-service DNS sale requires no minimum GB or hidden profit rule');
$legacy=json_decode($demo->snapshot,true);
unset($legacy['multi'],$legacy['tariff'],$legacy['panel_rate']);
$legacy['percent']=50;
$legacy['amounts']=['trial'=>1250,'max'=>5750,'reward'=>3000];
$legacy['costs']+=['gb'=>1500,'margin'=>20,'minimum_profit'=>36000];
$demo->snapshot=json_encode($legacy);
check(!App\Services\Growth\GiftPurchase::assess($demo,$vendor,30000,30,'v2ray'),'existing invitation retains old eligibility threshold');
check(!App\Services\Growth\GiftPurchase::assess($demo,$vendor,90000,0,'smartdns') && Campaigns::charges($legacy,'closed')===[625,0],'old links retain their original scope and prices');
$expires=time()+864000;
DB::table('v2_user')->where('id',1)->update(['service_type'=>'smartdns','expired_at'=>$expires,'transfer_enable'=>0]);
$snap=json_decode(DB::table('growth_gifts')->find(1)->snapshot,true);
$snap['rules']['service']='smartdns';
DB::table('growth_gifts')->where('id',1)->update(['state'=>'ready','snapshot'=>json_encode($snap)]);
$run->claim($b,$s,1,1);
$dns=DB::table('v2_user')->find(1);
[$dnsNotice]=$handler::notification(DB::table('growth_gifts')->find(1));
check(str_contains($dnsNotice,'۲ روز') && str_contains($dnsNotice,'Smart DNS'),'DNS confirmation includes days and service');
check($dns->expired_at===$expires+2*86400 && $dns->transfer_enable===0 && DB::table('growth_gifts')->find(1)->dns_days==2,'DNS reward extends time only');
$rule=['service'=>'smartdns','hours'=>12,'reward'=>2];
$plan=(object)['service_type'=>'smartdns','group_type'=>'time','group_id'=>2,'plan_key'=>'3m'];
DB::table('panel_tariff_groups')->insert(['id'=>2,'name'=>'DNS','enable'=>1,'is_default'=>1,'group_type'=>'time']);
DB::table('panel_plan')->insert(['default_price'=>90001,'id'=>2,'plan_key'=>'3m','tariff_group_id'=>2,'v2_plan_id'=>2,'enable'=>1]);
$account=(object)['account_tariff_group_id'=>2,'account_plan_key'=>'3m','service_type'=>'smartdns'];
$rate=Campaigns::sourceRate(UserBotSetting::find(2),$account,collect([$plan]));
check(Campaigns::amounts($rule,$rate)===['trial'=>501,'reward'=>2001,'max'=>2502],'DNS term uses panel price and rounds only at the end');
$plan->service_type=$account->service_type='v2ray';
DB::table('panel_user_tariff_prices')->insert(['panel_user_id'=>1,'tariff_group_id'=>2,'plan_key'=>'gig','price'=>1999]);
$rate=Campaigns::sourceRate($b,$account,collect([$plan]));
check(Campaigns::amounts($rules,$rate)['max']===4998,'timed subscription uses its own traffic rate');
$oldRules=['budget'=>200]+$rules;
DB::table('growth_campaigns')->where('id',$owned->id)->update(['rules'=>json_encode($oldRules)]);
check(Campaigns::live(UserBotSetting::find(2))->isEmpty() && $ctrl->index($req)['items'][0]['review'],'old caps require explicit reactivation');
$req->replace(['active'=>true,'revision'=>2,'version'=>4]);
$ctrl->toggle($req,$owned->id);
check(Campaigns::live(UserBotSetting::find(2))->count()===1,'old campaign can reactivate without old cap');
// A browser flag alone cannot enable previews or switch the target of an edit.
$before=$ctrl->index($req);
$balances=DB::table('panel_users')->sum('credit');
$issued=DB::table('growth_gifts')->count();
$req->replace(['preview'=>true]+$cfg);
blocked(fn()=>$ctrl->save($req),409,'preview request denied on normal panel');
$app->project='/www/wwwroot/panel-speedbox-test';
check(!$ctrl->index($req)['preview'],'active bot retains normal access on test');
DB::table('user_bot_settings')->where('id',2)->update(['is_enabled'=>0]);
$view=$ctrl->index($req);
check($view['preview'] && !$view['items'] && !isset($view['monthly_used']),'disabled test bot sees isolated workspace');
$ctrl->save($req);
$sample=$ctrl->index($req)['items'][0];
$req->replace(['preview'=>true,'active'=>true,'version'=>$view['version'],'revision'=>1]);
$ctrl->toggle($req,$sample['id']);
check($ctrl->index($req)['items'][0]['active'] && !$sample['legacy'],'test activation without Telegram');
$req->replace(['preview'=>true,'special_rate'=>37]+$dates+$view['costs']);
$ctrl->costs($req);
check(!isset($ctrl->index($req)['support']) && !isset(Campaigns::costs()['special']),'test settings independent of live prices');
DB::table('user_bot_settings')->where('id',2)->update(['is_enabled'=>1]);
blocked(fn()=>$ctrl->costs($req),409,'stale test settings blocked after reactivation');
check($ctrl->index($req)['items']===$before['items'] && !Campaigns::live(UserBotSetting::find(2))->contains('id',$sample['id']),'test data excluded from live reports and issuance');
DB::table('panel_users')->insert(['id'=>3,'email'=>'empty@test','role'=>2,'code'=>'empty','banned'=>0]);
$req->setUserResolver(fn()=>(object)['email'=>'empty@test','role'=>2]);
$view=$ctrl->index($req);
check($view['preview'] && !$view['items'] && !isset($view['costs']),'partner without bot sees own previews only');
$req->replace(['preview'=>true,'id'=>$sample['id'],'revision'=>2]+$cfg);
blocked(fn()=>$ctrl->save($req),409,'partner cannot edit admin preview');
$req->replace(['preview'=>true]+$cfg);
$ctrl->save($req);
$id=$ctrl->index($req)['items'][0]['id'];
$req->replace(['preview'=>true,'id'=>$id,'revision'=>1,'count'=>4]+$cfg);
$ctrl->save($req);
foreach ([2=>true,3=>false] as $revision=>$active) {
    $req->replace(compact('revision','active')+['preview'=>true,'version'=>$view['version']]);
    $ctrl->toggle($req,$id);
    $saved=$ctrl->index($req)['items'][0];
    check($saved['own'] && $saved['active']===$active && !isset($saved['rules']['count']) && !isset($saved['rules']['budget']),'partner preview persisted revision '.$revision);
}
check(DB::table('user_bot_settings')->count()===2 && DB::table('panel_users')->sum('credit')===$balances
    && DB::table('growth_gifts')->count()===$issued,'preview creates no bot, charges or gifts');
// An invitation belongs to the Tehran date on which the link was created.
$range=['from'=>'2026-12-10','to'=>'2026-12-10'];
$day=Carbon\CarbonImmutable::parse('2026-12-10 00:00:00','Asia/Tehran');
foreach ([1=>0,2=>-1,3=>86399,4=>86400,5=>30] as $giftId=>$offset) {
    $time=$day->addSeconds($offset)->setTimezone(date_default_timezone_get())->toDateTimeString();
    DB::table('growth_gifts')->where('id',$giftId)->update(['created_at'=>$time]);
}
$req->replace(['preview'=>true,'revision'=>4]+$range);
blocked(fn()=>$ctrl->report($req),403,'no partner can read the overall report');
blocked(fn()=>$ctrl->remove($req,$sample['id']),409,'preview partner cannot delete another preview');
$ctrl->remove($req,$id);
check(!$ctrl->index($req)['items'] && !DB::table('growth_campaigns')->find($id),'stopped preview without invitations deleted');
$req->setUserResolver(fn()=>(object)['email'=>'admin@test','role'=>1]);
DB::table('user_bot_settings')->where('id',2)->update(['is_enabled'=>0]);
check($ctrl->report($req)['stats']['invites']===0,'test workspace excludes all real invitations');
DB::beginTransaction();
DB::table('growth_campaigns')->where('id',$sample['id'])->update(['created_at'=>$day->setTimezone(date_default_timezone_get())->toDateTimeString()]);
$zero=$ctrl->report($req)['stats'];
check($zero['campaigns']===1 && $zero['invites']===0 && $zero['total_cost']===0,'a new campaign is visible before its first invite');
$req->replace(['scope'=>'partners','preview'=>true]+$range);
check($ctrl->report($req)['stats']['campaigns']===0,'empty partner scope excludes admin campaigns');
DB::rollBack();
DB::table('user_bot_settings')->where('id',2)->update(['is_enabled'=>1]);
blocked(fn()=>$ctrl->report($req),409,'stale preview cannot load real report');
$app->project='/www/wwwroot/panel-speedbox';
$req->replace($range);
$total=$ctrl->report($req)['stats'];
foreach (['direct'=>1,'partners'=>2,'all'=>3] as $filter=>$number) {
    $req->replace(['scope'=>$filter]+$range);
    check($ctrl->report($req)['stats']['invites']===$number,'report scope '.$filter);
}
check($total['invites']===3 && $total['campaigns']===3 && $total['trials']===1 && $total['rewards']===1,'Tehran dates include both boundaries across multiple owners');
DB::beginTransaction();
$inside=$day->setTimezone(date_default_timezone_get())->toDateTimeString();
DB::table('growth_campaigns')->where('id',1)->update(['created_at'=>$inside]);
DB::table('growth_campaigns')->insert(['setting_id'=>1,'owner_id'=>1,'title'=>'No links','rules'=>'{}',
    'starts'=>time(),'ends'=>time()+86400,'created_at'=>$inside]);
DB::table('growth_campaigns')->where('id',$sample['id'])->update(['created_at'=>$inside]);
foreach (['direct'=>1,'partners'=>3,'all'=>4] as $filter=>$number) {
    $req->replace(['scope'=>$filter]+$range);
    $mixed=$ctrl->report($req)['stats'];
    check($mixed['campaigns']===$number,'count silent and issuing campaigns exactly once for '.$filter);
}
check($mixed===array_replace($total,['campaigns'=>4]),'campaign count changes without inflating activity or costs');
DB::rollBack();
$req->replace(['from'=>'2026-12-09','to'=>'2026-12-10']);
check($ctrl->report($req)['stats']['invites']===4,'multi-day report excludes following midnight');
$req->replace(['from'=>'2026-12-15','to'=>'2026-12-15']);
check(array_sum($ctrl->report($req)['stats'])===0,'empty dates return zero counters');
$req->replace(['from'=>'2026-12-11','to'=>'2026-12-10']);
try {
    $ctrl->report($req);
    check(false,'reject reversed dates');
} catch (Illuminate\Validation\ValidationException $e) {check(true,'reject reversed dates');}
$list=$ctrl->index($req)['items'];
check($list[0]['seller']==='ادمین' && $list[1]['seller']==='A' && !$list[0]['can_remove'],'owner names and active campaign guard');
$req->replace(['revision'=>$list[1]['revision']]);
blocked(fn()=>$ctrl->remove($req,$new->id),409,'admin cannot remove seller campaigns');
$req->replace(['revision'=>$list[0]['revision']]);
blocked(fn()=>$ctrl->remove($req,$owned->id),422,'running campaign with invitations protected');
DB::table('growth_campaigns')->where('id',$owned->id)->update(['ends'=>time()-1]);
$ctrl->remove($req,$owned->id);
check(count($ctrl->index($req)['items'])===2,'ended campaign removed from list');
$req->replace($range);
check($ctrl->report($req)['stats']===$total,'deleted campaigns retain historical results');
$req->replace(['revision'=>$list[0]['revision']+1,'version'=>4,'active'=>true,'id'=>$owned->id]+$cfg);
blocked(fn()=>$ctrl->toggle($req,$owned->id),409,'cannot reactivate a deleted campaign');
blocked(fn()=>$ctrl->save($req),409,'cannot edit a deleted campaign');
$req->setUserResolver(fn()=>(object)['email'=>'owner@test','role'=>2]);
$req->replace(['revision'=>$list[1]['revision'],'version'=>4,'active'=>false]);
$ctrl->toggle($req,$new->id);
blocked(fn()=>$ctrl->remove($req,$new->id),409,'outdated revision cannot remove');
$req->replace(['revision'=>$list[1]['revision']+1]);
$ctrl->remove($req,$new->id);
check(DB::table('growth_gifts')->count()===$issued && DB::table('panel_users')->sum('credit')===$balances
    && count($ctrl->index($req)['items'])===1,'stopped campaign removed without changing invitations or wallet');
$req->replace($cfg);
$ctrl->save($req);
$draft=$ctrl->index($req)['items'][0];
$req->replace(['revision'=>1]);
$ctrl->remove($req,$draft['id']);
check(!DB::table('growth_campaigns')->find($draft['id']),'unused draft may be deleted');
$req->setUserResolver(fn()=>(object)['email'=>'empty@test','role'=>2]);
$app->project='/www/wwwroot/panel-speedbox';
blocked(fn()=>$ctrl->index($req),403,'normal panel still requires a bot');
DB::table('growth_campaigns')->delete();
foreach(array_reverse($extraMigrations) as $migrationStep) $migrationStep->down();
$contests->down();
$upgrade->down();
$migration->down();
check(!Illuminate\Support\Facades\Schema::hasTable('growth_gifts'),'migration rollback');
