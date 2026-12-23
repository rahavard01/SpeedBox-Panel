<?php

use App\Http\Controllers\Api\StoreController;
use App\Models\{User, UserBotOrder, UserBotSetting};
use App\Services\Store\{PartnerShop, Store};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/store-sqlite.php';

foreach (glob($root.'/database/migrations/*_store*.php') as $file) {
    $migration=require $file;
    if (basename($file)==='2026_12_22_000002_store_sale_access.php') break;
    $migration->up();
}
DB::statement('create table panel_users (id integer primary key, role integer, banned integer, code text, email text, credit integer, updated_at text)');
DB::statement('create table user_bot_settings (id integer primary key, owner_type text, owner_id integer, bot_token text, is_enabled integer)');
DB::statement('create table panel_transactions (panel_user_id, type, direction, status, amount, balance_before, balance_after, quantity, currency, performed_by_role, performed_by_id, reference_type, reference_id, idempotency_key unique, meta, created_at, updated_at)');
foreach ([1,2,3,4,5] as $i) {
    DB::table('panel_users')->insert(['id'=>$i,'role'=>$i===1?1:2,'banned'=>0,'code'=>"p$i",'email'=>"$i@example.test",'credit'=>5000000]);
    DB::table('user_bot_settings')->insert(['id'=>$i,'owner_type'=>$i===1?'admin':'partner','owner_id'=>$i,'bot_token'=>"$i:test",'is_enabled'=>1]);
}
foreach ([1,2,3] as $i) {
    DB::table('store_products')->insert(['id'=>$i,'title'=>"prior $i",'category'=>'test','kind'=>'text','partners'=>$i===1,'active'=>0]);
}
DB::table('store_product_access')->insert(['product_id'=>2,'partner_id'=>3]);
$migration->up();
same(DB::table('store_products')->orderBy('id')->pluck('sale_partners')->all(),[1,0,0]);
same(DB::table('store_product_sale_access')->where('product_id',2)->pluck('partner_id')->all(),[3]);

$controller=new StoreController();
$id=product(['partners'=>false,'partner_ids'=>[2,4],'sale_partners'=>false,'sale_partner_ids'=>[3,4]]);
for ($i=0;$i<6;$i++) {
    DB::table('store_units')->insert(['model_id'=>$id,'fingerprint'=>"item-$i",'secret'=>'test','created_at'=>now()]);
}
$listing=['items'=>[['id'=>$id,'revision'=>1,'price'=>2500000,'enabled'=>true]]];
foreach ([1,2,3,4,5] as $i) {
    $canBuy=in_array($i,[1,2,4]);
    $canSell=in_array($i,[1,3,4]);
    $u=User::findOrFail($i);
    $bot=UserBotSetting::findOrFail($i);
    $r=new Request();
    $r->setUserResolver(fn()=>$u);
    same(PartnerShop::visible($u),$canBuy);
    same($controller->index($r)['items']->contains('id',$id),$canBuy);
    if ($i!==1) same($controller->tariffs($r)['items']->contains('id',$id),$canBuy);
    same($controller->prices($r)['items']->contains('id',$id),$canSell);
    $save=fn()=>DB::transaction(fn()=>StoreController::savePrices($bot,$listing));
    if ($canSell) $save(); else rejects($save);
    same(Store::listing($bot)->contains('id',$id),$canSell);
    if (!$canBuy) rejects(fn()=>Store::reserve($i,$id,1,2000000,"denied-$i"));
}
same(DB::table('panel_transactions')->count(),0);
same(Store::available($id)->count(),6);
$old=Store::reserve(1,$id,1,2000000,'admin');
same($old->cost,0);
same(Store::reserve(2,$id,1,2000000,'direct',viaTelegram:true)->cost,2000000);
same(User::find(2)->credit,3000000);
$bot=UserBotSetting::find(3);
$payment=(new UserBotOrder)->forceFill(['id'=>45,'amount'=>2500000,'payment_method'=>'card']);
$viaBot=fn($key)=>Store::reserve(3,$id,1,2000000,$key,null,$bot,'123',$payment);
same($viaBot('sale')->state,'pending');
same(Store::available($id)->count(),3);
rejects(fn()=>product(['id'=>$id,'revision'=>1,'sale_partners'=>false,'sale_partner_ids'=>[1]]));
rejects(fn()=>product(['id'=>$id,'revision'=>1,'partners'=>false,'partner_ids'=>[999]]));
product(['id'=>$id,'revision'=>1,'partners'=>false,'partner_ids'=>[],'sale_partners'=>false,'sale_partner_ids'=>[3]]);
same(Store::listing($bot)->contains('id',$id),true);
same(Store::listing(UserBotSetting::find(4))->contains('id',$id),false);
same(Store::listing(UserBotSetting::find(1))->contains('id',$id),true);
rejects(fn()=>Store::reserve(2,$id,1,2000000,'revoked'));
product(['id'=>$id,'revision'=>2,'partners'=>true,'sale_partners'=>false]);
rejects(fn()=>$viaBot('revoked-sale'));
same(Store::directCatalog(User::find(3))->exists(),true);
same(Store::listing($bot)->isEmpty(),true);
same(Store::available($id)->count(),3);
same(DB::table('panel_transactions')->count(),2);
same(DB::table('store_prices')->where('setting_id',3)->value('enabled'),0);
product(['id'=>$id,'revision'=>3,'partners'=>false,'sale_partners'=>true]);
same(Store::listing($bot)->isEmpty(),true);
same(PartnerShop::visible(User::find(3)),false);
same(PartnerShop::visible(User::find(1)),true);
$migration->down();
same(DB::table('store_product_access')->where('product_id',2)->value('partner_id'),3);
echo "Store access: $checks checks passed\n";
