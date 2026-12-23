<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\StoreController;
use App\Models\{User, UserBotSetting, UserBotOrder, UserBotSession};
use App\Http\Controllers\Api\UserBotWebhookController;
use App\Services\UserBot\{UserBotCardOrderApprovalService,UserBotOrderDeliveryService};
use Illuminate\Http\Request;
use App\Services\Store\{Store, StoreBot};
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DigitalStoreTest extends TestCase
{
    private array $product;
    private UserBotSetting $bot;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach ([
            'panel_users' => 'email, partner_plan_type, role integer, banned integer default 0, code, credit integer default 900, updated_at',
            'panel_transactions' => 'panel_user_id integer,plan_key_after,type,status,direction,balance_before,balance_after,amount integer,meta,currency,quantity,performed_by_id,performed_by_role,reference_type,reference_id integer,idempotency_key unique,created_at,updated_at',
            'panel_wallet_card_topups'=>'payable_amount_irt,sms_match_key,created_at,paid_at,sms_paid_at',
            'v2_user'=>'email',
            'panel_tariff_groups'=>'name,service_type',
            'panel_crypto_topups'=>'network,tx_hash,status,paid_at',
        ] as $table=>$cols) DB::statement("create table $table (id integer primary key autoincrement,$cols)");
        DB::statement('create table speedbox_crypto_payment_claims (id text primary key,owner_type,owner_id,tx_hash,network,created_at,updated_at)');
        $this->app['migration.repository']->createRepository();
        $files = [
            '2026_06_06_000001_create_user_bot_tables',
            '2026_06_06_161421_add_group_name_to_user_bot_plans_table',
            '2026_06_06_165044_add_order_code_to_user_bot_orders_table',
            '2026_06_06_999001_add_support_username_to_user_bot_settings_table',
            '2026_06_22_120000_add_crypto_payment_to_user_bot_orders',
            '2026_06_22_130000_add_bsc_check_columns_to_user_bot_orders',
            '2026_07_26_000001_add_card_sms_auto_approve_fields',
            '2026_07_27_000002_create_user_bot_sms_tables',
            '2026_07_27_000003_add_card_processing_fields_to_user_bot_orders',
            '2026_10_05_000001_add_expiry_warning_tracking_to_user_bot_sessions_table',
            '2026_10_10_000004_add_user_bot_traffic_warning_tracking',
            '2026_12_12_000001_add_payment_confirmation_to_user_bot_orders',
            '2026_12_13_000001_create_user_bot_offers',
        ];
        app('migrator')->run(array_map(fn ($file) => database_path("migrations/$file.php"), $files));
        (require database_path('migrations/2026_12_15_000003_user_bot_accounts.php'))->up();
        (require database_path('migrations/2026_12_20_000001_digital_store.php'))->up();
        (require database_path('migrations/2026_12_20_000002_store_bot_orders.php'))->up();
        (require database_path('migrations/2026_12_20_000003_flat_store_products.php'))->up();
        (require database_path('migrations/2026_12_21_000001_store_support_delivery.php'))->up();
        (require database_path('migrations/2026_12_21_000002_store_reseller_supply.php'))->up();
        (require database_path('migrations/2026_12_22_000001_store_exchange_pricing.php'))->up();
        (require database_path('migrations/2026_12_22_000002_store_sale_access.php'))->up();
        (require database_path('migrations/2026_06_19_040237_create_support_ticket_tables.php'))->up();
        (require database_path('migrations/2026_06_19_165640_add_ticket_number_to_support_tickets.php'))->up();
        foreach ([1,2,3] as $id) DB::table('panel_users')->insert(['id'=>$id,'role'=>$id===1 ? 1 : 2,'code'=>"R$id",'email'=>"$id@example.test",'partner_plan_type'=>'time']);
        $this->login(1);
        $this->product=['category'=>'Cards','title'=>'Gift','kind'=>'text','threshold'=>1,
            'partners'=>true,'partner_ids'=>[],'sale_partners'=>true,'sale_partner_ids'=>[],'cost'=>200];
        $this->postJson('/api/store/products',$this->product)->assertOk();
        $this->postJson('/api/store/products/1/units',['input'=>"CODE-1\nCODE-2\nCODE-1\nx",'confirm'=>true])
            ->assertOk()->assertExactJson(['valid'=>2,'duplicates'=>[3],'invalid'=>[4]]);
        $this->bot=UserBotSetting::create(['owner_type'=>'partner','owner_id'=>2,'is_enabled'=>true,'bot_token'=>'123:example',
            'webhook_secret'=>'local','active_users_only'=>false,'card_payment_enabled'=>true,
            'card_number'=>'0000000000000000','card_holder'=>'Demo','owner_telegram_chat_id'=>'50']);
        StoreController::savePrices($this->bot,['enabled'=>true,'items'=>[['enabled'=>true,'price'=>45000,'revision'=>1,'id'=>1]]]);
    }

    private function login(int $id): void
    {
        Sanctum::actingAs(User::findOrFail($id));
    }

    private function message(string|array $input, string $chat='23'): void
    {
        $base=['chat'=>['id'=>$chat,'type'=>'private'],'from'=>['id'=>$chat],'message_id'=>101];
        $msg=is_array($input) ? $input : ['text'=>$input];
        $body=isset($msg['data']) ? ['callback_query'=>['id'=>'click','message'=>$base,'from'=>$base['from']]+$msg]
            : ['message'=>$base+$msg];
        app(UserBotWebhookController::class)->handle(Request::create('/','POST',$body),'partner',2,'local');
    }

    private function chooseProduct(): void
    {
        $this->message(StoreBot::MENU);
        $state=UserBotSession::firstOrFail()->state_data;
        $this->assertSame('categories',$state['screen']);
        $this->message('▫️ Cards');
        $state=UserBotSession::firstOrFail()->state_data;
        $this->assertSame('products',$state['screen']);
        $this->message(array_key_first($state['choices']));
    }

    private function card(bool $instant=false): UserBotOrder
    {
        Http::fake(['*'=>Http::response(['ok'=>true,'result'=>['message_id'=>45]])]);
        $this->bot->update(['card_sms_auto_approve_enabled'=>$instant]);
        $this->chooseProduct();
        $this->assertSame('buy_select_payment_method',UserBotSession::first()->state);
        $this->message('💳 کارت به کارت');
        return UserBotOrder::firstOrFail();
    }

    private function paid(): UserBotOrder
    {
        $order=$this->card();
        $this->message(['photo'=>[['file_id'=>'test','file_unique_id'=>'receipt']]]);
        $this->assertSame('pending',$order->refresh()->status);
        $result=app(UserBotCardOrderApprovalService::class)->approve($order,'manual');
        $this->assertTrue($result['ok']);
        return $order->refresh();
    }

    public function test_direct_purchase_is_private_atomic_and_idempotent(): void
    {
        $this->login(2);
        $this->postJson('/api/store/products',$this->product)->assertForbidden();
        $this->deleteJson('/api/store/products/1')->assertForbidden();
        $buy=['id'=>1,'cost'=>200,'quantity'=>2,'key'=>(string)Str::uuid(),'note'=>'private'];
        $this->postJson('/api/store/buy',$buy)->assertOk()->assertJson(['id'=>1]);
        $this->postJson('/api/store/buy',$buy)->assertOk()->assertJson(['id'=>1]);
        $this->assertDatabaseHas('panel_users',['id'=>2,'credit'=>500]);
        $this->assertDatabaseCount('panel_transactions',1);
        $this->assertDatabaseMissing('store_units',['secret'=>'CODE-1']);
        $this->getJson('/api/store/orders')->assertDontSee('CODE-1');
        $this->login(3);
        $this->postJson('/api/store/orders/1/reveal')->assertNotFound();
        $this->patchJson('/api/store/orders/1/note',['note'=>'someone'])->assertNotFound();
        $this->login(1);
        $this->getJson('/api/store/orders')->assertDontSee('private');
        $this->postJson('/api/store/orders/1/reveal')->assertNotFound();
        $this->login(2);
        $this->postJson('/api/store/orders/1/reveal')->assertJson(['units'=>['CODE-1','CODE-2']]);
        $this->login(1);
        $this->postJson('/api/store/orders/1/action',['action'=>'refund'])->assertUnprocessable();
    }

    public function test_price_change_updates_bot_and_preserves_pending_order(): void
    {
        $order=$this->card();
        $quote=['selected_plan'=>['model_id'=>1,'cost'=>200,'bot_id'=>Store::botId($this->bot)],'amount'=>45000];
        $this->assertTrue(Store::quote($this->bot,$quote));
        $this->product['id']=1;
        $this->product['cost']=250;
        $this->product['revision']=1;
        $this->postJson('/api/store/products',$this->product)->assertOk();
        $this->assertSame(57000,(int)Store::listing($this->bot)->sole()->price);
        $this->assertFalse(Store::quote($this->bot,$quote));
        $quote['selected_plan']['cost']=250;
        $quote['amount']=57000;
        $this->assertTrue(Store::quote($this->bot,$quote));
        $this->assertDatabaseHas('store_orders',['bot_order_id'=>$order->id,'cost'=>200,'sale_amount'=>45000]);
        $this->assertSame(1, Store::available(1)->count());
        $this->travel(31)->minutes();
        Store::expire();
        $this->assertSame(2,Store::available(1)->count());
        $this->assertDatabaseHas('store_orders',['state'=>'expired']);
    }

    public function test_failed_debit_and_short_stock_leave_no_order(): void
    {
        $this->login(2);
        $buy=['id'=>1,'cost'=>200,'quantity'=>3,'key'=>(string)Str::uuid()];
        $this->postJson('/api/store/buy',$buy)->assertUnprocessable();
        DB::table('panel_users')->where('id',2)->update(['credit'=>150]);
        $this->postJson('/api/store/buy',['quantity'=>1]+$buy)->assertUnprocessable();
        $this->assertDatabaseCount('store_orders',0);
        $this->assertSame(2,Store::available(1)->count());
        $this->assertDatabaseCount('panel_transactions',0);
    }

    public function test_receipt_stays_reserved_and_approval_is_idempotent(): void
    {
        $order=$this->card();
        $this->assertSame('store',$order->order_type);
        $this->assertNull($order->account_email);
        $this->assertSame(45000,$order->amount);
        $this->assertSame('card_waiting_payment',$order->status);
        $this->message(['photo'=>[['file_id'=>'file','file_unique_id'=>'unique']]]);
        $this->travel(31)->minutes();
        Store::expire();
        $this->assertDatabaseHas('store_orders',['state'=>'receipt']);
        $this->getJson('/api/store')->assertOk()->assertJsonPath('items.0.counts.reserved',1)->assertJsonPath('items.0.counts.sold',0);
        $this->assertSame(1,Store::available(1)->count());
        $this->assertDatabaseCount('panel_transactions',0);
        $this->message(['data'=>'userbot_approve:'.$order->id],'50');
        $this->message(['data'=>'userbot_approve:'.$order->id],'50');
        $this->assertSame('done',$order->refresh()->status);
        $this->assertDatabaseHas('store_orders',['state'=>'opened']);
        $this->getJson('/api/store')->assertOk()->assertJsonPath('items.0.counts.reserved',0)->assertJsonPath('items.0.counts.sold',1);
        $this->assertDatabaseHas('panel_users',['id'=>2,'credit'=>700]);
        $this->assertDatabaseCount('panel_transactions',1);
        $this->assertDatabaseCount('v2_user',0);
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'sendInvoice'));
        $this->message(['data'=>'store:open:1']);
        $this->assertDatabaseHas('store_orders',['state'=>'opened']);
        Http::assertSent(fn($r)=>str_contains($r['text']??'', '<tg-spoiler>CODE-1</tg-spoiler>') && $r['protect_content']);
    }

    public function test_back_and_rejection_release_stock(): void
    {
        $this->card();
        $this->message(StoreBot::BACK);
        $this->assertSame(2,Store::available(1)->count());
        $this->assertSame('buy_select_payment_method',UserBotSession::first()->state);
        $this->message('💳 کارت به کارت');
        $this->message(['photo'=>[['file_id'=>'file','file_unique_id'=>'unique']]]);
        $this->message(['data'=>'userbot_reject:2'],'50');
        $this->assertSame(2,Store::available(1)->count());
        $this->assertDatabaseHas('store_orders',['state'=>'rejected']);
        $this->assertDatabaseCount('panel_transactions',0);
    }

    public function test_sms_confirmation_and_manual_return(): void
    {
        DB::table('store_products')->update(['kind'=>'file']);
        $order=$this->card(true);
        $this->assertNotNull($order->card_sms_payable_amount);
        $result=app(UserBotCardOrderApprovalService::class)->approve($order,'sms');
        $this->assertTrue($result['ok']);
        app(UserBotOrderDeliveryService::class)->notifyApproved($this->bot,$order->refresh(),$result,'sms');
        $this->assertDatabaseHas('store_orders',['state'=>'sent']);
        $this->postJson('/api/store/orders/1/action',['action'=>'refund','returned'=>true])->assertForbidden();
        $this->login(3);
        $this->postJson('/api/store/orders/1/action',['action'=>'refund','returned'=>true])->assertNotFound();
        $this->login(2);
        $this->postJson('/api/store/orders/1/action',['action'=>'refund'])->assertUnprocessable();
        $this->postJson('/api/store/orders/1/action',['action'=>'refund','returned'=>true])->assertOk();
        $this->assertDatabaseHas('panel_transactions',['type'=>'store_refund','amount'=>200,'performed_by_role'=>'user','performed_by_id'=>2]);
        $this->assertDatabaseHas('panel_users',['id'=>2,'credit'=>900]);
        $this->assertSame(1,Store::available(1)->count());
        $this->assertDatabaseHas('user_bot_orders',['status'=>'refunded']);
    }

    public function test_store_price_toggle_belongs_to_the_seller(): void
    {
        $this->login(2);
        $this->patchJson('/api/store/prices',['enabled'=>true,'item'=>['id'=>1,'revision'=>1,'enabled'=>true,'price'=>0]])->assertUnprocessable();
        $this->patchJson('/api/store/prices',['enabled'=>true,'item'=>['id'=>1,'revision'=>1,'enabled'=>true,'price'=>50000]])->assertOk();
        $this->assertSame(50000,Store::listing($this->bot)->first()->price);
        $this->patchJson('/api/store/prices',['item'=>['id'=>1,'revision'=>1,'enabled'=>false]])->assertOk();
        $this->assertCount(0,Store::listing($this->bot));
    }

    public function test_verified_crypto_uses_the_same_fulfillment_and_cannot_charge_twice(): void
    {
        Http::fake(['*'=>Http::response(['ok'=>true,'result'=>['message_id'=>23]])]);
        $this->chooseProduct();
        $session=UserBotSession::firstOrFail();
        $order=UserBotOrder::create(['setting_id'=>$this->bot->id,'session_id'=>$session->id,
            'order_type'=>'store','order_code'=>'ORDER-1','plan_key'=>'store:1','amount'=>45000,
            'payment_method'=>'crypto','crypto_asset'=>'USDT','crypto_network'=>'TRC20','crypto_amount'=>1.001,
            'status'=>'crypto_pending','crypto_expires_at'=>now()->addMinutes(30),
            'payload'=>['telegram_chat_id'=>'23','selected_plan'=>$session->state_data['selected_plan']]]);
        $service=app(\App\Services\UserBotCryptoOrderVerifier::class);
        $mark=new \ReflectionMethod($service,'markPaidAndApprove');
        $tx=['tx_hash'=>'fake-crypto-ref','amount'=>1.001,'network'=>'TRC20'];
        $mark->invoke($service,$order,$tx);
        $mark->invoke($service,$order,$tx);
        $this->assertSame('done',$order->refresh()->status);
        $this->assertDatabaseHas('store_orders',['payment_method'=>'crypto','state'=>'opened','sale_amount'=>45000]);
        $this->assertDatabaseCount('panel_transactions',1);
        $this->assertDatabaseCount('speedbox_crypto_payment_claims',1);
    }

    public function test_pending_payment_is_rechecked_when_choosing_card(): void
    {
        Http::fake(['*'=>Http::response(['ok'=>true,'result'=>['message_id'=>23]])]);
        $this->chooseProduct();
        DB::table('store_prices')->update(['price'=>55000]);
        $this->message('💳 کارت به کارت');
        $this->assertDatabaseCount('user_bot_orders',0);
        $this->assertSame(2,Store::available(1)->count());
    }

    public function test_sms_after_credit_change_keeps_reserved_unit_and_can_be_retried(): void
    {
        $order=$this->card(true);
        DB::table('panel_users')->where('id',2)->update(['credit'=>0]);
        $approval=app(UserBotCardOrderApprovalService::class);
        $this->assertFalse($approval->approve($order,'sms')['ok']);
        $this->assertDatabaseHas('store_orders',['state'=>'review']);
        $this->getJson('/api/store')->assertOk()->assertJsonPath('items.0.counts.reserved',1)->assertJsonPath('items.0.counts.sold',0);
        $this->travel(35)->minutes();
        Store::expire();
        $this->assertSame(1,Store::available(1)->count());
        DB::table('panel_users')->where('id',2)->update(['credit'=>900]);
        $this->assertTrue($approval->retrySms($order->id)['ok']);
        $this->assertDatabaseCount('panel_transactions',1);
        $this->assertDatabaseHas('store_orders',['state'=>'ready']);
    }

    public function test_file_stock_checks_before_import_and_delivers_only_to_owner(): void
    {
        $this->postJson('/api/store/products',['title'=>'Guide','kind'=>'file']+$this->product)->assertOk();
        $file=\Illuminate\Http\UploadedFile::fake()->createWithContent('guide.txt','sample guide');
        foreach ([0,1] as $flag) {
            $this->post('/api/store/products/2/units',['files'=>[$file],'confirm'=>$flag])
                ->assertOk()->assertJson(['valid'=>1]);
            $this->assertSame($flag,Store::available(2)->count());
        }
        $o=Store::reserve(2,2,1,200,'file');
        $this->login(2);
        $raw=$this->postJson("/api/store/orders/{$o->id}/reveal")->assertOk()->json('units.0');
        $this->assertSame(['product.txt',base64_encode('sample guide')],json_decode($raw,true));
    }

    public function test_bot_delivery_is_only_marked_after_the_document_or_code_is_sent(): void
    {
        $this->paid();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['*'=>Http::sequence()->push(['ok'=>true])->pushStatus(503)->push(['ok'=>true])
            ->push(['ok'=>true])->push(['ok'=>true])]);
        $session = new \App\Models\UserBotSession();
        $session->telegram_chat_id='23';
        $handler = new StoreBot(new \App\Services\UserBot\UserBotTelegram($this->bot->bot_token),$this->bot,$session);
        $handler->handle('store:open:1','first',1);
        $this->assertDatabaseHas('store_orders',['state'=>'requested','delivered_at'=>null]);
        $handler->handle('store:open:1','retry',1);
        $this->assertDatabaseHas('store_orders',['state'=>'opened']);
        $this->assertNotNull(DB::table('store_orders')->value('delivered_at'));
        $this->assertDatabaseCount('panel_transactions',1);
    }

    public function test_disabling_shop_preserves_the_receipt_without_exposing_another_chat(): void
    {
        $this->paid();
        $this->assertSame([[StoreBot::MENU]],StoreBot::rows($this->bot,UserBotSession::first()));
        StoreController::savePrices($this->bot,['items'=>[['id'=>1,'revision'=>1,'enabled'=>false]]]);
        $session = new \App\Models\UserBotSession();
        $session->telegram_chat_id='23';
        $this->assertSame([[StoreBot::MENU]],StoreBot::rows($this->bot,$session));
        $session->telegram_chat_id='24';
        $this->assertSame([],StoreBot::rows($this->bot,$session));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        Store::contents(1,2,$this->bot,'24');
    }

    public function test_access_restrictions_apply_to_panel_price_api_and_bot(): void
    {
        $edit=['id'=>1,'revision'=>1,'partners'=>false,'partner_ids'=>[2],'sale_partners'=>false,'sale_partner_ids'=>[2]]+$this->product;
        $this->postJson('/api/store/products',$edit)->assertOk();
        $this->getJson('/api/store')->assertJsonPath('items.0.partner_ids',[2]);
        $this->login(3);
        $this->getJson('/api/store')->assertJsonCount(0,'items');
        $this->getJson('/api/store/prices')->assertJsonCount(0,'items');
        $this->postJson('/api/store/buy',['id'=>1,'cost'=>200,'quantity'=>1,'key'=>(string)Str::uuid()])->assertUnprocessable();
        $this->login(2);
        $this->getJson('/api/store/prices')->assertOk()->assertExactJson(['items'=>[
            ['id'=>1,'category'=>'Cards','title'=>'Gift','custom'=>'','price'=>45000,'enabled'=>true,'revision'=>2],
        ]]);
        $this->patchJson('/api/store/prices',['item'=>['id'=>1,'revision'=>1,'enabled'=>true,'price'=>55000]])->assertUnprocessable();
        $this->assertCount(1,Store::listing($this->bot));
        $this->login(1);
        $this->postJson('/api/store/products',['revision'=>2,'partner_ids'=>[],'sale_partner_ids'=>[]]+$edit)->assertOk();
        $this->assertCount(0,Store::listing($this->bot));
        $this->assertDatabaseHas('store_prices',['model_id'=>1,'enabled'=>0]);
        $this->login(2);
        $this->patchJson('/api/store/prices',['item'=>['id'=>1,'revision'=>3,'enabled'=>true,'price'=>55000]])->assertUnprocessable();
    }

    public function test_sort_conflicts_and_table_status(): void
    {
        $this->postJson('/api/store/products',['title'=>'Another']+$this->product)->assertOk();
        $sort=['ids'=>[2,1],'previous'=>[1,2]];
        $this->patchJson('/api/store/products/order',['ids'=>[1,1]]+$sort)->assertUnprocessable();
        $this->patchJson('/api/store/products/order',$sort)->assertOk();
        $this->patchJson('/api/store/products/order',$sort)->assertUnprocessable();
        $this->getJson('/api/store')->assertJsonPath('items.0.title','Another');
        $this->patchJson('/api/store/products/1/status',['active'=>false])->assertOk();
        $this->assertCount(0,Store::listing($this->bot));
        $this->login(2);
        $this->patchJson('/api/store/products/1/status',['active'=>true])->assertForbidden();
        $this->patchJson('/api/store/products/order',$sort)->assertForbidden();
        $this->getJson('/api/store')->assertJsonCount(1,'items');
        $this->login(1);
        $this->patchJson('/api/store/products/1/status',['active'=>true])->assertOk();
        $this->assertCount(1,Store::listing($this->bot));
    }

    public function test_archive_never_breaks_existing_purchases_or_exposes_stock(): void
    {
        $this->paid();
        $this->login(1);
        $this->deleteJson('/api/store/products/1',['revision'=>1,'stock'=>2])->assertUnprocessable();
        $this->deleteJson('/api/store/products/1',['revision'=>1,'stock'=>1])->assertOk();
        $this->getJson('/api/store')->assertJsonCount(0,'items');
        $this->patchJson('/api/store/products/1/status',['active'=>true])->assertNotFound();
        $this->assertSame([[StoreBot::MENU]],StoreBot::rows($this->bot,UserBotSession::first()));
        $this->message(['data'=>'store:open:1']);
        $this->assertDatabaseHas('store_orders',['state'=>'opened','id'=>1]);
        $this->assertDatabaseCount('panel_transactions',1);
        $this->postJson('/api/store/products',$this->product)->assertOk();
        $this->getJson('/api/store')->assertJsonPath('items.0.stock',0);
    }

    public function test_existing_grouped_catalog_becomes_individual_products_without_reassigning_stock(): void
    {
        $this->paid();
        DB::table('store_products')->update(['kind'=>'code']);
        DB::table('store_models')->update(['label'=>'US']);
        DB::table('store_models')->insert(['product_id'=>1,'label'=>'UK','cost'=>300,'active'=>false]);
        DB::table('store_units')->whereNull('order_id')->update(['model_id'=>2]);
        $migration=require database_path('migrations/2026_12_20_000003_flat_store_products.php');
        $migration->up();
        $items=Store::catalog(false)->get();
        $this->assertSame(['Gift US','Gift UK'],$items->pluck('title')->all());
        $this->assertSame([0,1],$items->pluck('stock')->all());
        $this->assertSame(['text','text'],$items->pluck('kind')->all());
        $this->assertSame(['Gift US'],Store::listing($this->bot)->pluck('title')->all());
        $this->assertSame(['CODE-1'],Store::contents(1,2,$this->bot,'23'));
        DB::table('store_channels')->update(['enabled'=>false]);
        $migration->up();
        $this->assertDatabaseHas('store_prices',['model_id'=>1,'enabled'=>false]);
        $this->assertDatabaseCount('store_products',2);
    }

    public function test_history_only_shop_and_order_number_keyboard(): void
    {
        $order=$this->paid();
        StoreController::savePrices($this->bot,['items'=>[['id'=>1,'revision'=>1,'enabled'=>false]]]);
        $this->message('/start');
        $this->message(StoreBot::MENU);
        $this->assertSame([[StoreBot::HISTORY],[StoreBot::BACK]],Http::recorded()->last()[0]['reply_markup']['keyboard']);
        $this->message(StoreBot::HISTORY);
        $this->assertSame([['خرید Gift - '.$order->order_code],[StoreBot::BACK]],Http::recorded()->last()[0]['reply_markup']['keyboard']);
        $this->message('خرید Gift - '.$order->order_code);
        $this->assertStringContainsString('تاریخ سفارش',Http::recorded()->last()[0]['text']);
        $this->message(StoreBot::BACK);
        $this->assertSame('categories',UserBotSession::first()->state_data['screen']);
        $this->login(2);
        $this->postJson('/api/store/orders/1/action',['action'=>'refund','returned'=>true])->assertUnprocessable();
    }

    public function test_history_filtering_and_scope(): void
    {
        $this->paid();
        $this->login(2);
        $today=now()->toDateString();
        $this->getJson('/api/store/orders?start='.$today.'&end='.$today)->assertOk()->assertJsonCount(1,'data');
        $this->getJson('/api/store/orders?start='.now()->addDay()->toDateString())->assertJsonCount(0,'data');
        $this->getJson('/api/store/orders?q=Gift')->assertOk()->assertJsonCount(1,'data');
        $this->getJson('/api/store/orders?q=R2')->assertOk()->assertJsonCount(1,'data');
        $this->login(3);
        $this->getJson('/api/store/orders?q=Gift')->assertOk()->assertJsonCount(0,'data');
    }

    public function test_store_tariffs_include_only_the_current_partners_active_products(): void
    {
        $this->getJson('/api/store/tariffs')->assertForbidden();
        $this->postJson('/api/store/products',['id'=>1,'revision'=>1,'partners'=>false,'partner_ids'=>[2],'sale_partners'=>false,'sale_partner_ids'=>[2]]+$this->product)->assertOk();
        $this->login(2);
        $this->getJson('/api/store/tariffs')->assertOk()->assertExactJson(['items'=>[
            ['id'=>1,'category'=>'Cards','title'=>'Gift','cost'=>200],
        ]]);
        $this->login(3);
        $this->getJson('/api/store/tariffs')->assertOk()->assertJsonCount(0,'items');
        $this->login(1);
        $this->patchJson('/api/store/products/1/status',['active'=>false])->assertOk();
        $this->login(2);
        $this->getJson('/api/store/tariffs')->assertOk()->assertJsonCount(0,'items');
    }

    public function test_order_search_preserves_buyer_at_checkout_and_limits_partner_scope(): void
    {
        Http::fake(['*'=>Http::response(['ok'=>true,'result'=>['message_id'=>23]])]);
        $this->chooseProduct();
        $session=UserBotSession::firstOrFail();
        $session->update(['is_logged_in'=>true,'account_email'=>'client@R2.com','telegram_username'=>'first_user']);
        UserBotOrder::create(['setting_id'=>$this->bot->id,'session_id'=>$session->id,
            'order_type'=>'store','order_code'=>'193875','plan_key'=>'store:1','amount'=>45000,
            'payment_method'=>'crypto','status'=>'crypto_pending','crypto_expires_at'=>now()->addMinutes(30),
            'payload'=>['telegram_chat_id'=>'23','selected_plan'=>$session->state_data['selected_plan']]]);
        $session->update(['account_email'=>'other@R2.com','telegram_username'=>'next_user']);
        $this->login(2);
        foreach (['client-R2','@first_user','۱۹۳۸۷۵'] as $term) {
            $this->getJson('/api/store/orders?q='.urlencode($term))->assertOk()->assertJsonCount(1,'data')
                ->assertJsonPath('data.0.buyer','client-R2')->assertJsonPath('data.0.telegram','first_user');
        }
        $this->getJson('/api/store/orders?q=next_user')->assertOk()->assertJsonCount(0,'data');
        $this->login(3);
        $this->getJson('/api/store/orders?q=first_user')->assertOk()->assertJsonCount(0,'data');
    }

    private function manualProduct(?int $capacity=2): void
    {
        $this->postJson('/api/store/products',['title'=>'Activation','kind'=>'support','capacity'=>$capacity,
            'instructions'=>'Keep order number']+$this->product)->assertOk();
    }

    private function manualBot(): void
    {
        $this->manualProduct(1);
        $this->bot->update(['support_username'=>'demo_support']);
        StoreController::savePrices($this->bot,['items'=>[
            ['id'=>1,'revision'=>1,'enabled'=>false],
            ['id'=>2,'revision'=>1,'enabled'=>true,'price'=>45000],
        ]]);
    }

    public function test_panel_support_checkout_ticket_stock_and_delivery_are_atomic(): void
    {
        $this->manualProduct();
        $this->login(2);
        $input=['id'=>2,'quantity'=>2,'key'=>(string)Str::uuid(),'cost'=>200];
        foreach ([1,2] as $_) $this->postJson('/api/store/buy',$input)->assertOk()->assertJsonPath('ticket_id',1);
        $this->assertDatabaseCount('support_tickets',1);
        $this->assertDatabaseHas('support_tickets',['subject'=>'دریافت Activation - SB-1','user_id'=>2]);
        $this->assertDatabaseCount('support_ticket_messages',1);
        $this->assertDatabaseCount('panel_transactions',1);
        $this->getJson('/api/store')->assertJsonPath('items.1.stock',0);
        $this->postJson('/api/store/buy',['key'=>(string)Str::uuid()]+$input)->assertUnprocessable();
        $this->postJson('/api/store/orders/1/reveal')->assertNotFound();
        $this->postJson('/api/store/orders/1/support',['action'=>'deliver'])->assertForbidden();
        $this->login(3);
        $this->getJson('/api/tickets/1')->assertNotFound();
        $this->postJson('/api/store/orders/1/support',['action'=>'deliver'])->assertNotFound();
        $this->login(1);
        $this->getJson('/api/store')->assertJsonPath('pending',1);
        $this->postJson('/api/store/orders/1/support',['action'=>'deliver'])->assertOk();
        $this->postJson('/api/store/orders/1/support',['action'=>'deliver'])->assertUnprocessable();
        $this->getJson('/api/store')->assertJsonPath('pending',0);
        $this->postJson('/api/store/orders/1/action',['action'=>'refund'])->assertUnprocessable();
        $this->assertDatabaseHas('store_orders',['state'=>'opened','delivered_by'=>1]);
    }

    public function test_support_sales_require_contact_and_expiry_restores_capacity_once(): void
    {
        $this->manualBot();
        $this->bot->update(['support_username'=>null]);
        $this->assertCount(0,Store::listing($this->bot));
        $this->login(2);
        $this->patchJson('/api/store/prices',['item'=>['id'=>2,'revision'=>1,'enabled'=>true,'price'=>45000]])->assertUnprocessable();
        $this->bot->update(['support_username'=>'demo_support']);
        $order=$this->card();
        $this->assertSame(0,Store::listing($this->bot)->first()->stock);
        $order->update(['status'=>'cancelled']);
        Store::syncPayment($order);
        $this->assertSame(1,Store::listing($this->bot)->first()->stock);
    }

    public function test_reseller_chat_has_support_and_only_the_seller_can_confirm_delivery(): void
    {
        $this->manualBot();
        $order=$this->paid();
        StoreBot::sendApproved($order);
        Http::assertSent(fn($r)=>str_contains($r['text']??'','تحویل از طریق پشتیبانی') && !str_contains($r['text'],'غیرآنی'));
        $this->getJson('/api/store')->assertJsonPath('pending',0);
        $this->getJson('/api/store/orders')->assertJsonPath('data.0.can_manage',false);
        Http::assertSent(fn($r)=>($r['reply_markup']['inline_keyboard'][0][0]['url']??'')==='https://t.me/demo_support');
        $this->assertDatabaseCount('support_tickets',0);
        $this->travel(48)->hours();
        Store::expire();
        $this->message(StoreBot::HISTORY);
        $this->message('خرید Activation - '.$order->order_code);
        $this->assertStringNotContainsString('پرداخت شما با موفقیت',Http::recorded()->last()[0]['text']);
        $this->assertStringContainsString('در انتظار تحویل',Http::recorded()->last()[0]['text']);
        $this->assertStringContainsString('Keep order number',Http::recorded()->last()[0]['text']);
        $this->assertDatabaseHas('store_orders',['state'=>'sent','delivered_at'=>null]);
        $this->postJson('/api/store/orders/1/support',['action'=>'deliver'])->assertForbidden();
        $this->login(2);
        $this->getJson('/api/store/orders')->assertJsonPath('pending',1);
        foreach ([1,2] as $_) $this->postJson('/api/store/orders/1/support',['action'=>'ticket'])->assertJsonPath('ticket_id',1);
        $this->assertDatabaseCount('support_tickets',1);
        $this->postJson('/api/store/orders/1/support',['action'=>'deliver'])->assertOk()->assertJsonPath('notified',true);
        Http::assertSent(fn($r)=>str_contains($r['text']??'','سفارش شما تحویل داده شد') && empty($r['reply_markup']));
        $this->message('خرید Activation - '.$order->order_code);
        $this->assertStringContainsString('وضعیت سفارش: تحویل داده شد',Http::recorded()->last()[0]['text']);
        $this->assertEmpty(Http::recorded()->last()[0]['reply_markup']??null);
        $this->assertDatabaseHas('store_orders',['state'=>'opened','delivered_by'=>2]);
        $this->assertDatabaseCount('panel_transactions',1);
    }

    public function test_support_refund_restores_credit_and_capacity_without_a_secret(): void
    {
        $this->manualBot();
        $order=$this->paid();
        $flow='/api/store/orders/1/support';
        $refund=['action'=>'refund','returned'=>true];
        $this->postJson($flow,['action'=>'not_supplied'])->assertUnprocessable();
        $this->login(2);
        $this->postJson('/api/store/orders/1/action',$refund)->assertUnprocessable();
        $this->assertDatabaseHas('user_bot_orders',['status'=>'done']);
        $this->postJson($flow,['action'=>'request_cancel'])->assertOk();
        $this->assertSame(['status'=>'skipped'],StoreBot::sendApproved($order));
        $this->message(StoreBot::HISTORY);
        $this->message('خرید Activation - '.$order->order_code);
        $this->assertStringContainsString('وضعیت سفارش شما در حال بررسی است',Http::recorded()->last()[0]['text']);
        $this->assertStringNotContainsString('برای دریافت محصول',Http::recorded()->last()[0]['text']);
        $this->postJson($flow,['action'=>'request_cancel'])->assertUnprocessable();
        $this->postJson($flow,['action'=>'not_supplied'])->assertForbidden();
        $this->postJson($flow,['action'=>'deliver'])->assertUnprocessable();
        $this->postJson('/api/store/orders/1/action',$refund)->assertUnprocessable();
        $this->login(1);
        $this->getJson('/api/store/orders')->assertJsonPath('pending',1)->assertJsonPath('data.0.supply_state','requested');
        $this->postJson($flow,['action'=>'not_supplied'])->assertOk();
        $this->message('خرید Activation - '.$order->order_code);
        $this->assertStringContainsString('در انتظار بازپرداخت',Http::recorded()->last()[0]['text']);
        $this->assertFalse(StoreBot::notify(1));
        $this->postJson($flow,['action'=>'supplied'])->assertUnprocessable();
        $this->assertDatabaseCount('panel_transactions',1);
        $this->assertDatabaseHas('store_orders',['supply_state'=>'not_supplied','supply_decided_by'=>1]);
        $this->postJson('/api/store/orders/1/action',['action'=>'refund','returned'=>true])->assertForbidden();
        $this->login(3);
        $this->postJson('/api/store/orders/1/action',['action'=>'refund','returned'=>true])->assertNotFound();
        $this->login(2);
        $this->postJson('/api/store/orders/1/action',['action'=>'refund'])->assertUnprocessable();
        $this->postJson('/api/store/orders/1/action',['action'=>'refund','returned'=>true])->assertOk();
        $this->assertDatabaseHas('panel_transactions',['type'=>'store_refund','amount'=>200,'performed_by_role'=>'user','performed_by_id'=>2]);
        $this->postJson('/api/store/orders/1/action',['action'=>'refund','returned'=>true])->assertUnprocessable();
        $this->assertDatabaseHas('panel_users',['id'=>2,'credit'=>900]);
        $this->assertSame(1,Store::listing($this->bot)->first()->stock);
        $this->assertDatabaseCount('panel_transactions',2);
    }

    public function test_unlimited_support_and_failed_charge_do_not_leave_orphan_tickets(): void
    {
        $this->manualProduct(null);
        $this->login(2);
        $this->postJson('/api/store/buy',['id'=>2,'cost'=>200,'quantity'=>5,'key'=>(string)Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('support_tickets',0);
        Store::reserve(2,2,3,200,'unlimited');
        $this->assertDatabaseHas('store_products',['id'=>2,'capacity'=>null]);
        $this->assertDatabaseCount('support_tickets',1);
    }

    public function test_store_invoice_keeps_buyer_at_payment_and_matches_order_number(): void
    {
        $order=$this->card();
        $payload=$order->payload;
        $payload['store_username']='demo-R2';
        $order->update(['payload'=>$payload]);
        $this->message(['photo'=>[['file_id'=>'test','file_unique_id'=>'receipt']]]);
        app(UserBotCardOrderApprovalService::class)->approve($order->refresh(),'manual');
        $this->getJson('/api/admin/transactions')->assertOk()->assertJsonPath('0.affected_users.0','demo-R2')
            ->assertJsonPath('0.plan_label','Gift - '.$order->order_code);
        $this->login(2);
        $this->getJson('/api/user/transactions')->assertOk()->assertJsonPath('0.username','demo-R2');
        Store::reserve(2,1,1,200,'panel-direct');
        $this->getJson('/api/user/transactions')->assertOk()->assertJsonPath('0.affected_users.0','R2')
            ->assertJsonPath('0.plan_label','Gift - SB-2');
    }

    public function test_support_edit_cannot_overwrite_a_new_reservation(): void
    {
        $this->manualProduct();
        Store::reserve(2,2,1,200,'reserve');
        $edit=['id'=>2,'revision'=>1,'category'=>'Cards','title'=>'Activation','capacity'=>5,'kind'=>'support']+$this->product;
        $this->postJson('/api/store/products',['previous_capacity'=>2]+$edit)->assertUnprocessable();
        $this->postJson('/api/store/products',['previous_capacity'=>1]+$edit)->assertOk();
        $this->postJson('/api/store/products/2/units',['input'=>'dummy','confirm'=>true])->assertNotFound();
        $this->getJson('/api/store')->assertJsonPath('items.1.stock',5);
    }

    public function test_admin_bot_delivery_is_not_a_partner_debit_and_failed_notice_can_be_retried(): void
    {
        $this->manualBot();
        $this->bot->update(['owner_type'=>'admin','owner_id'=>1]);
        $session=UserBotSession::create(['setting_id'=>$this->bot->id,'telegram_chat_id'=>'23','telegram_user_id'=>'23','state'=>'guest']);
        $order=UserBotOrder::create(['setting_id'=>$this->bot->id,'session_id'=>$session->id,
            'order_type'=>'store','order_code'=>'123456','plan_key'=>'store:2','amount'=>45000,
            'payment_method'=>'crypto','status'=>'crypto_pending','crypto_expires_at'=>now()->addMinutes(30),
            'payload'=>['telegram_chat_id'=>'23','selected_plan'=>['model_id'=>2,'cost'=>200,'bot_id'=>'123']]]);
        $order->update(['payment_confirmed_at'=>now(),'status'=>'crypto_checking']);
        $this->assertTrue(DB::transaction(fn()=>Store::fulfill($order))['ok']);
        $this->assertDatabaseCount('panel_transactions',0);
        $this->login(2);
        $this->postJson('/api/store/orders/1/support',['action'=>'deliver'])->assertNotFound();
        $this->login(1);
        Http::fake(['*'=>Http::sequence()->pushStatus(503)->push(['ok'=>true,'result'=>['message_id'=>45]])]);
        $this->postJson('/api/store/orders/1/support',['action'=>'deliver'])->assertOk()->assertJsonPath('notified',false);
        $this->assertDatabaseHas('store_orders',['state'=>'opened','notice_at'=>null,'delivered_by'=>1]);
        $this->postJson('/api/store/orders/1/action',['action'=>'retry'])->assertOk();
        $this->postJson('/api/store/orders/1/action',['action'=>'retry'])->assertUnprocessable();
        $this->assertDatabaseCount('panel_transactions',0);
    }

    public function test_direct_cancellation_credits_once_on_both_statements(): void
    {
        Store::reserve(2,1,2,200,'direct-cancel');
        $uri='/api/store/orders/1/action';
        $this->login(2);
        $this->postJson($uri,['action'=>'refund'])->assertForbidden();
        $this->login(1);
        $this->postJson($uri,['action'=>'refund'])->assertOk();
        $this->postJson($uri,['action'=>'refund'])->assertUnprocessable();
        $this->assertDatabaseCount('panel_transactions',2);
        $this->assertDatabaseHas('panel_users',['id'=>2,'credit'=>900]);
        $this->assertDatabaseHas('panel_transactions',['type'=>'store_refund','amount'=>400,'direction'=>'credit','performed_by_id'=>1]);
        foreach ([1=>'/api/admin/transactions',2=>'/api/user/transactions'] as $actor=>$path) {
            $this->login($actor);
            $this->getJson($path)->assertOk()->assertJsonFragment(['type'=>'store_refund','plan_label'=>'Gift - SB-1']);
        }
    }

    public function test_owner_recovers_only_confirmed_orders_once(): void
    {
        $payment=$this->card(true);
        $uri='/api/store/orders/1/action';
        $this->login(2);
        $this->postJson($uri,['action'=>'recover'])->assertUnprocessable();
        DB::table('panel_users')->where('id',2)->update(['credit'=>0]);
        $this->assertFalse(app(UserBotCardOrderApprovalService::class)->approve($payment,'sms')['ok']);
        $this->login(1);
        $this->getJson('/api/store/orders')->assertOk()->assertJsonPath('data.0.can_recover',false)->assertJsonPath('data.0.review_message','اعتبار کیف پول نماینده کافی نیست.');
        $this->postJson($uri,['action'=>'recover'])->assertForbidden();
        $this->login(3);
        $this->postJson($uri,['action'=>'recover'])->assertNotFound();
        $this->login(2);
        $this->getJson('/api/store/orders')->assertJsonPath('data.0.can_recover',true)
            ->assertJsonPath('data.0.review_message','اعتبار شما کافی نیست. پس از شارژ دوباره تلاش کنید.');
        $this->postJson($uri,['action'=>'recover'])->assertUnprocessable();
        DB::table('panel_users')->where('id',2)->update(['credit'=>900]);
        $this->postJson($uri,['action'=>'recover'])->assertOk();
        $this->postJson($uri,['action'=>'recover'])->assertUnprocessable();
        $this->assertSame('done',$payment->refresh()->status);
        $this->assertDatabaseCount('panel_transactions',1);
        $this->assertDatabaseHas('panel_users',['id'=>2,'credit'=>700]);
    }

    public function test_resending_a_purchase_is_scoped_to_its_seller(): void
    {
        $this->manualBot();
        $this->paid();
        $uri='/api/store/orders/1/action';
        $this->postJson($uri,['action'=>'retry'])->assertForbidden();
        $this->login(3);
        $this->postJson($uri,['action'=>'retry'])->assertNotFound();
        $this->login(2);
        $this->postJson($uri,['action'=>'retry'])->assertOk();
        $this->postJson($uri,['action'=>'retry'])->assertUnprocessable();
        $this->assertDatabaseCount('panel_transactions',1);
    }
    public function test_recovery_reuses_confirmed_crypto_claim_and_cannot_charge_twice(): void
    {
        Http::fake(['*'=>Http::response(['ok'=>true,'result'=>['message_id'=>23]])]);
        $this->chooseProduct();
        $session=UserBotSession::firstOrFail();
        $order=UserBotOrder::create(['setting_id'=>$this->bot->id,'session_id'=>$session->id,
            'order_type'=>'store','order_code'=>'ORDER-1','plan_key'=>'store:1','amount'=>45000,
            'payment_method'=>'crypto','crypto_asset'=>'USDT','crypto_network'=>'TRC20','crypto_amount'=>1.001,
            'status'=>'crypto_pending','crypto_expires_at'=>now()->addMinutes(30),
            'payload'=>['telegram_chat_id'=>'23','selected_plan'=>$session->state_data['selected_plan']]]);
        $service=app(\App\Services\UserBotCryptoOrderVerifier::class);
        $mark=new \ReflectionMethod($service,'markPaidAndApprove');
        $tx=['tx_hash'=>'fake-crypto-ref','amount'=>1.001,'network'=>'TRC20'];
        DB::table('panel_users')->where('id',2)->update(['credit'=>0]);
        $mark->invoke($service,$order,$tx);
        $this->assertSame('crypto_retry_pending',$order->refresh()->status);
        $this->login(2);
        $this->getJson('/api/store/orders')->assertJsonPath('data.0.can_recover',true);
        DB::table('panel_users')->where('id',2)->update(['credit'=>900]);
        $this->postJson('/api/store/orders/1/action',['action'=>'recover'])->assertOk();
        $this->postJson('/api/store/orders/1/action',['action'=>'recover'])->assertUnprocessable();
        $this->assertSame('done',$order->refresh()->status);
        $this->assertDatabaseHas('store_orders',['payment_method'=>'crypto','state'=>'opened','sale_amount'=>45000]);
        $this->assertDatabaseCount('panel_transactions',1);
        $this->assertDatabaseCount('speedbox_crypto_payment_claims',1);
    }


    public function test_receipt_must_be_confirmed_before_panel_retry(): void
    {
        $payment=$this->card();
        $this->message(['photo'=>[['file_id'=>'test','file_unique_id'=>'receipt']]]);
        $this->login(2);
        $this->postJson('/api/store/orders/1/action',['action'=>'recover'])->assertUnprocessable();
        DB::table('panel_users')->where('id',2)->update(['credit'=>0]);
        $this->assertFalse(app(UserBotCardOrderApprovalService::class)->approve($payment->refresh(),'manual')['ok']);
        $this->getJson('/api/store/orders')->assertJsonPath('data.0.can_recover',true);
        DB::table('panel_users')->where('id',2)->update(['credit'=>900]);
        $this->postJson('/api/store/orders/1/action',['action'=>'recover'])->assertOk();
        $this->assertSame('done',$payment->refresh()->status);
        $this->assertDatabaseCount('panel_transactions',1);
        $this->assertDatabaseHas('store_orders',['state'=>'opened']);
    }

    public function test_supply_closes_refund_even_without_customer_delivery(): void
    {
        $this->manualBot();
        $this->paid();
        $flow='/api/store/orders/1/support';
        $refund=['action'=>'refund','returned'=>true];
        $this->login(2);
        $this->postJson($flow,['action'=>'ticket'])->assertOk();
        $this->postJson('/api/store/orders/1/action',$refund)->assertUnprocessable();
        $this->login(1);
        $this->postJson($flow,['action'=>'supplied'])->assertOk();
        $this->postJson($flow,['action'=>'not_supplied'])->assertUnprocessable();
        $this->login(2);
        $this->postJson($flow,['action'=>'request_cancel'])->assertUnprocessable();
        $this->postJson('/api/store/orders/1/action',$refund)->assertUnprocessable();
        $this->assertDatabaseHas('store_orders',['supply_state'=>'supplied','delivered_at'=>null]);
        $this->assertDatabaseHas('user_bot_orders',['status'=>'done']);
        $this->assertDatabaseHas('panel_users',['id'=>2,'credit'=>700]);
        $this->assertDatabaseCount('panel_transactions',1);
        $this->postJson($flow,['action'=>'deliver'])->assertOk();
    }

    public function test_admin_can_deny_cancellation_after_offline_supply(): void
    {
        $this->manualBot();
        $this->paid();
        $uri='/api/store/orders/1/support';
        $this->login(3);
        $this->postJson($uri,['action'=>'request_cancel'])->assertNotFound();
        $this->login(2);
        $this->postJson($uri,['action'=>'request_cancel'])->assertOk();
        $this->login(1);
        $this->postJson($uri,['action'=>'supplied'])->assertOk();
        $this->login(2);
        $this->postJson('/api/store/orders/1/action',['action'=>'refund','returned'=>true])->assertUnprocessable();
        $this->postJson($uri,['action'=>'deliver'])->assertOk();
        $this->assertDatabaseCount('panel_transactions',1);
    }
}
