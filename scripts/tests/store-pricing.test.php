<?php

use App\Http\Controllers\Api\StoreController;
use App\Models\UserBotSetting;
use App\Services\CryptoRateService;
use App\Services\Store\{Store, StorePricing};
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require __DIR__.'/store-sqlite.php';
$market = new class extends CryptoRateService {
    public float $value=150000;
    public int $calls=0;
    public function tomanRate(string $asset): float
    {
        if ($asset!=='usdt') throw new LogicException('Wrong currency');
        $this->calls++;
        if ($this->value<0) throw new RuntimeException('offline');
        return $this->value;
    }
};
$app->instance(CryptoRateService::class, $market);
Carbon::setTestNow('2026-12-22 10:00:00');
function tick(float $rate): void
{
    global $market;
    $market->value=$rate;
    Carbon::setTestNow(now()->addMinutes(5));
    StorePricing::tick();
}
function snapshot(int $id): array
{
    return [
        DB::table('store_models')->find($id)->cost,
        DB::table('store_prices')->where('model_id',$id)->orderBy('setting_id')->pluck('price')->all(),
    ];
}
foreach (glob($root.'/database/migrations/*_store*.php') as $file) {
    if (basename($file) > '2026_12_22_000002_store_sale_access.php') continue;
    $migration=require $file;
    $migration->up();
    if (basename($file)==='2026_12_22_000001_store_exchange_pricing.php') $pricingMigration=$migration;
}
DB::statement('create table panel_users (id integer primary key, role integer, banned integer, code text, email text)');
DB::statement('create table user_bot_settings (id integer primary key, owner_type text, owner_id integer)');
$id=product();
same(DB::table('store_models')->find($id)->fx_rate,null);
tick(150000);
same($market->calls,0);
foreach ([2500000,3000000,2222222,0] as $i=>$price) {
    DB::table('store_prices')->insert(['model_id'=>$id,'setting_id'=>$i+1,'price'=>$price,'cost'=>2000000,
        'description'=>'test','enabled'=>$i<2,'stars'=>0]);
}
DB::table('store_orders')->insert(['owner_id'=>1,'payload'=>'test','request_key'=>'test','model_id'=>$id,'title'=>'old',
    'kind'=>'text','quantity'=>1,'cost'=>2000000,'sale_amount'=>2500000,'debit'=>1,'state'=>'pending']);
product(['id'=>$id,'revision'=>1,'cost'=>2100000,'pricing_mode'=>'fixed']);
same(snapshot($id),[2100000,[2625000,3150000,2334000,0]]);
same(DB::table('store_prices')->pluck('enabled')->all(),[1,1,0,0]);
same(DB::table('store_prices')->where('cost',2100000)->count(),4);
rejects(fn()=>product(['id'=>$id,'revision'=>1]));
product(['id'=>$id,'revision'=>2]);
same(snapshot($id),[2000000,[2500000,3000000,2222222,0]]);
rejects(fn()=>product(['id'=>$id,'revision'=>3,'pricing_mode'=>'exchange','quote'=>150000]));
same((new StoreController)->exchangeRate(new Request())['rate'],150000);
rejects(fn()=>product(['id'=>$id,'revision'=>3,'pricing_mode'=>'exchange','quote'=>140000]));
product(['id'=>$id,'revision'=>3,'pricing_mode'=>'exchange','quote'=>150000]);
$other=product(['title'=>'بدون ربات','pricing_mode'=>'exchange','quote'=>150000]);
$fixed=product(['title'=>'ثابت']);
tick(157500);
same(snapshot($id),[2100000,[2625000,3150000,2334000,0]]);
same(snapshot($other),[2100000,[]]);
same(snapshot($fixed),[2000000,[]]);
same(DB::table('store_products')->find(1)->revision,5);
tick(157500);
same(DB::table('store_products')->find(1)->revision,5);
$bot=new UserBotSetting();
$bot->forceFill(['id'=>3,'bot_token'=>'321:test','owner_id'=>1,'owner_type'=>'admin','is_enabled'=>true]);
$save=fn($rev,$price)=>DB::transaction(fn()=>StoreController::savePrices($bot,['items'=>[
    ['id'=>$id,'revision'=>$rev,'enabled'=>false,'price'=>$price,'description'=>'updated'],
]]));
rejects(fn()=>$save(4,1500000));
$save(5,2334000);
tick(150000);
same(snapshot($id),[2000000,[2500000,3000000,2222222,0]]);
tick(135000);
same(snapshot($id),[1800000,[2250000,2700000,2000000,0]]);
$save(7,2160000);
tick(190000);
same(StorePricing::status()['pending'],true);
same(snapshot($id)[0],1800000);
tick(135000);
same(StorePricing::status()['pending'],false);
tick(150000);
same(snapshot($id)[0],1800000);
tick(150000);
same(snapshot($id),[2000000,[2500000,3000000,2400000,0]]);
same(DB::table('store_prices')->where('setting_id',3)->value('description'),'updated');
same(DB::table('store_prices')->pluck('enabled')->all(),[1,1,0,0]);
tick(0);
tick(-1);
tick(NAN);
same(StorePricing::status()['available'],false);
same(snapshot($id)[0],2000000);
product(['id'=>$id,'revision'=>8,'description'=>'new']);
same(DB::table('store_models')->find($id)->fx_rate,150000);
tick(153000);
same(snapshot($id),[2040000,[2550000,3060000,2448000,0]]);
product(['id'=>$id,'revision'=>10,'pricing_mode'=>'fixed','cost'=>1000000]);
tick(156000);
same(snapshot($id),[1000000,[1250000,1500000,1200000,0]]);
same(snapshot($other),[2080000,[]]);
rejects(fn()=>product(['id'=>$id,'revision'=>11,'cost'=>1500000000]));
same(snapshot($id),[1000000,[1250000,1500000,1200000,0]]);
same(DB::table('store_products')->find(1)->revision,11);
same(DB::table('store_orders')->value('sale_amount'),2500000);
same(DB::table('store_orders')->value('cost'),2000000);
same(DB::table('store_orders')->value('state'),'pending');
same(StorePricing::scale(123456,100,101),125000);
same(StorePricing::scale(2000000000,2000000000,1999999999),2000000000);
$admin=new Request();
$admin->setUserResolver(fn()=>(object)['id'=>1,'role'=>1,'credit'=>0]);
$partner=new Request();
$partner->setUserResolver(fn()=>(object)['id'=>5,'role'=>2,'credit'=>0]);
$controller=new StoreController();
same($controller->index($admin)['items']->firstWhere('id',$id)->pricing_mode,'fixed');
same($controller->index($admin)['items']->firstWhere('id',$other)->fx_rate,150000);
same(property_exists($controller->index($partner)['items']->first(),'fx_rate'),false);
DB::table('store_channels')->insert(['setting_id'=>2,'bot_id'=>'123','enabled'=>true]);
DB::table('user_bot_settings')->insert(['id'=>2,'owner_type'=>'partner','owner_id'=>5]);
$partnerBot=new UserBotSetting();
$partnerBot->forceFill(['id'=>2,'bot_token'=>'123:test','owner_id'=>5,'owner_type'=>'partner','is_enabled'=>true]);
same(Store::listing($partnerBot)->firstWhere('id',$id)->price,1500000);
product(['id'=>$id,'revision'=>11,'pricing_mode'=>'exchange','quote'=>156000,'cost'=>1560000]);
tick(163800);
same(Store::listing($partnerBot)->firstWhere('id',$id)->price,2457000);
same(snapshot($id)[0],1638000);
product(['id'=>$id,'revision'=>13,'pricing_mode'=>'exchange','quote'=>163800,'cost'=>3000000]);
tick(155610);
same(snapshot($id),[2850000,[3563000,4275000,3420000,0]]);
same(DB::table('store_models')->find($id)->fx_rate,163800);
product(['id'=>$id,'revision'=>15,'sale_partners'=>false,'pricing_mode'=>'fixed']);
same(Store::listing($partnerBot)->isEmpty(),true);
same(DB::table('store_prices')->where('setting_id',2)->value('enabled'),0);
same(DB::table('store_prices')->where('setting_id',1)->value('enabled'),1);
$high=product(['title'=>'سقف قیمت','cost'=>2000000000,'pricing_mode'=>'exchange','quote'=>155610]);
tick(160000);
same(snapshot($high)[0],2000000000);
same(snapshot($other)[0],2134000);
DB::table('store_products')->where('id',$other)->update(['deleted_at'=>now()]);
tick(158000);
same(snapshot($other)[0],2134000);
same($controller->index($admin)['items']->firstWhere('id',$other),null);
$edge=product(['title'=>'تغییر جزئی']);
DB::table('store_prices')->insert(['model_id'=>$edge,'setting_id'=>2,'cost'=>2000000,
    'price'=>2500500,'enabled'=>true,'stars'=>0]);
foreach ([
    [1999900,2500500], [1999000,2500000], [1999900,2500500],
    [2000000,2500500], [2000100,2501000], [2000000,2500500],
] as $step=>[$cost,$expected]) {
    product(['title'=>'تغییر جزئی','id'=>$edge,'revision'=>$step+1,'cost'=>$cost]);
    same(snapshot($edge),[$cost,[$expected]]);
    same(Store::listing($partnerBot)->firstWhere('id',$edge)->price,$expected);
}
$linked=product(['title'=>'نوسان جزئی','pricing_mode'=>'exchange','quote'=>158000,'cost'=>2000500]);
foreach ([[157999,2000500],[157842,1999000],[157999,2000500],[158000,2000500],
    [158001,2001000],[158000,2000500]] as [$rate,$expected]) {
    tick($rate);
    same(snapshot($linked),[$expected,[]]);
}
same(StorePricing::scale(500,1000,999),500);
same(StorePricing::scale(0,1000,999),0);
$migration->down();
$pricingMigration->down();
same($db->schema()->hasColumn('store_models','fx_rate'),false);
echo "Store pricing: $checks checks passed\n";
