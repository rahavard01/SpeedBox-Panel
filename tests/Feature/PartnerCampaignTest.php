<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Growth\PartnerCampaignBot;
use App\Services\Growth\PartnerCampaigns as C;
use App\Services\PanelWallet\PanelWalletCardTopupApprovalService;
use App\Services\WalletReceiptService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PartnerCampaignTest extends TestCase
{
    private const API = '/api/admin/partner-campaigns';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        foreach ([
            'panel_bot_sessions' => 'panel_user_id integer,chat_id',
            'panel_users' => 'role integer default 2,banned integer default 0,name,code,email,credit integer default 0,telegram_user_id,referred_by_id,ref_commission_rate,updated_at',
            'panel_referrals' => 'referrer_id integer,referee_id integer,status,decided_at',
            'panel_wallet_card_topups' => 'user_id integer,amount_irt integer,payable_amount_irt integer,status,created_at,updated_at,paid_at,transaction_id,sms_paid_at,sms_match_key,approval_source,notified_at,commission_notified_at,commission_paid,commission_tx_id,meta',
            'panel_crypto_topups' => 'user_id integer,amount_irt integer,status,created_at,updated_at,paid_at,asset,network,tx_hash,crypto_amount,meta,telegram_notified_at',
            'user_bot_orders' => 'payment_method,crypto_network,crypto_tx_hash,crypto_paid_at,status',
            'panel_wallet_receipts' => 'user_id integer,amount integer,status,method,path,card_topup_id,created_at,updated_at,commission_paid,commission_tx_id,notified_at,meta',
            'panel_transactions' => 'panel_user_id integer,type,plan_key_after,status,direction,balance_before,balance_after,amount integer,meta,currency,quantity,performed_by_id,performed_by_role,reference_type,reference_id integer,idempotency_key unique,created_at,updated_at',
            'speedbox_subscription_reservations' => 'transaction_id integer unique,state,activated_at',
        ] as $name => $cols) {
            DB::statement("create table $name (id integer primary key autoincrement,$cols)");
        }
        DB::statement('create table speedbox_crypto_payment_claims (id text primary key,network,tx_hash,owner_type,owner_id,created_at,updated_at)');
        (require database_path('migrations/2026_12_17_000001_partner_campaigns.php'))->up();
        foreach ([1, 2, 3, 4, 5] as $id) {
            DB::table('panel_users')->insert(['id' => $id, 'role' => $id === 1 ? 1 : 2, 'code' => 'R'.$id, 'name' => 'Rep', 'email' => $id.'@example.test']);
        }
        (require database_path('migrations/2026_12_19_000001_partner_leagues.php'))->up();
        $this->login(1);
    }

    private function login(int $id): void
    {
        Sanctum::actingAs(User::findOrFail($id));
    }

    private function rules(array $values = []): array
    {
        return $values + ['kind' => 'charge', 'mode' => 'tier', 'starts_at' => now()->subDay()->format('Y-m-d H:i'), 'ends_at' => now()->addDay()->format('Y-m-d H:i'),
            'steps' => array_map(
                fn ($amount) => ['min' => $amount, 'value' => $amount === 1000000 ? 5 : 10],
                C::AMOUNTS,
            )];
    }

    private function campaign(array $values = []): int
    {
        $id = $this->postJson(self::API, $this->rules($values))->assertOk()->json('id');
        $this->patchJson(self::API.'/'.$id, ['revision' => 1])->assertOk();

        return $id;
    }

    private function transaction(string $type, int $amount, int $user = 3, array $extra = []): int
    {
        return DB::table('panel_transactions')->insertGetId($extra + ['panel_user_id' => $user, 'type' => $type, 'direction' => 'debit', 'amount' => $amount, 'status' => 'success', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function crypto(int $user = 2, int $amount = 3000000): int
    {
        $id = DB::table('panel_crypto_topups')->insertGetId(['user_id' => $user, 'amount_irt' => $amount, 'status' => 'paid', 'created_at' => now()]);

        return $this->transaction('wallet_topup_crypto', $amount, $user, ['direction' => 'credit', 'reference_type' => 'panel_crypto_topup', 'reference_id' => $id]);
    }

    public function test_crypto_approval_credits_base_and_gift_once(): void
    {
        $this->campaign();
        $order = \App\Models\PanelCryptoTopup::create(['user_id' => 2, 'amount_irt' => 1000000, 'network' => 'TRC20', 'asset' => 'USDT', 'crypto_amount' => 10, 'status' => 'checking']);
        $this->assertSame(50000, C::paymentGift($order, 'crypto'));
        $verifier = app(\App\Services\CryptoTopupVerifier::class);
        $paid = new \ReflectionMethod($verifier, 'markPaid');
        foreach ([1, 2] as $call) {
            $paid->invoke($verifier, $order, ['tx_hash' => 'fixture', 'amount' => 10, 'network' => 'TRC20']);
        }
        $this->assertSame(1050000, (int) DB::table('panel_users')->find(2)->credit);
        $this->assertSame(50000, C::paymentGift($order->fresh(), 'crypto'));
        $this->assertSame(2, DB::table('panel_transactions')->count());
    }

    public function test_latest_receipt_amount_and_rejected_or_uncommitted_payments(): void
    {
        $id = $this->campaign();
        $this->postJson(self::API, $this->rules(['id' => $id, 'revision' => 2, 'mode' => 'percent', 'steps' => [['min' => 1, 'value' => 12]]]))->assertOk();
        $this->assertEmpty(C::offers(2));
        $this->patchJson(self::API.'/'.$id, ['revision' => 3])->assertOk();
        DB::table('panel_wallet_receipts')->insert(['user_id' => 2, 'amount' => 1000000, 'status' => 'submitted', 'method' => 'card', 'created_at' => now()]);
        $source = $this->transaction('wallet_topup_card', 1000000, 2, ['status' => 'pending', 'direction' => 'credit', 'reference_id' => 1, 'reference_type' => 'panel_wallet_receipt']);
        C::settle($source);
        DB::beginTransaction();
        C::afterPayment($this->crypto());
        DB::rollBack();
        $this->assertSame(0, DB::table('partner_campaign_rewards')->count());
        app(WalletReceiptService::class)->approve(1, 1, 3000000);
        $this->assertSame(3360000, (int) DB::table('panel_users')->find(2)->credit);
        $this->assertSame(3000000, (int) DB::table('panel_transactions')->find($source)->amount);
        $this->getJson(self::API.'/report?campaign='.$id.'&start='.now()->toDateString().'&end='.now()->toDateString())->assertOk()->assertJsonPath('summary.spent', 360000);
    }

    public function test_draft_activation_and_uncapped_rewards_for_all_partners(): void
    {
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'items')->assertJsonMissingPath('partners');
        $this->postJson(self::API, $this->rules(['mode' => 'fixed']))->assertUnprocessable();
        $this->postJson(self::API, $this->rules(['steps' => [['min' => 1000000, 'value' => 101]]]))->assertUnprocessable();
        $this->postJson(self::API, $this->rules(['steps' => [['min' => 1000000, 'value' => 10]]]))->assertUnprocessable();
        $id = $this->postJson(self::API, $this->rules(['partners' => [2]]))->assertOk()->json('id');
        $this->assertEmpty(C::offers(2));
        $this->assertSame(0, DB::table('partner_campaign_periods')->count());
        $this->patchJson(self::API.'/'.$id, ['revision' => 1])->assertOk();
        $this->getJson(self::API)->assertOk()->assertJsonPath('items.0.can_remove', false);
        $this->deleteJson(self::API.'/'.$id, ['revision' => 2])->assertConflict();
        $this->login(2);
        $this->postJson(self::API, $this->rules())->assertForbidden();
        $this->getJson(self::API.'/report')->assertForbidden();
        $this->getJson('/api/partner-campaigns?quotes=1')->assertOk()->assertJsonPath('crypto.3000000', 300000)->assertJsonPath('card.3000000', 300000);
        $this->assertSame(300000, C::quote(C::offers(3), 3000000, 'card'));
        $tx = $this->crypto();
        C::settle($tx);
        C::settle($tx);
        $this->assertSame(300000, (int) DB::table('panel_users')->find(2)->credit);
        C::settle($this->crypto());
        C::settle($this->crypto());
        C::settle($this->crypto(4));
        $this->assertSame(900000, (int) DB::table('panel_users')->find(2)->credit);
        $this->assertSame(300000, (int) DB::table('panel_users')->find(4)->credit);
        $this->getJson('/api/partner-campaigns')->assertOk()->assertJsonCount(3, 'rewards')->assertJsonCount(1, 'offers');
        $this->login(1);
        $this->deleteJson(self::API.'/'.$id, ['revision' => 2])->assertConflict();
        $this->getJson(self::API)->assertOk()->assertJsonPath('items.0.topup_total', 12000000)
            ->assertJsonPath('items.0.spent', 1200000)->assertJsonMissingPath('items.0.count');
        $this->getJson(self::API.'/report?kind=charge')->assertOk()->assertJsonPath('summary.spent', 1200000)->assertJsonMissingPath('summary.invites');
        $this->getJson(self::API.'/report?kind=referral')->assertOk()->assertJsonPath('summary.spent', 0)->assertJsonMissingPath('summary.charges');

        $latePayment = $this->crypto();
        $this->travel(1)->minutes();
        $this->patchJson(self::API.'/'.$id, ['revision' => 2])->assertOk();
        $this->getJson(self::API)->assertOk()->assertJsonPath('items.0.can_remove', true);
        $this->deleteJson(self::API.'/'.$id, ['revision' => 2])->assertConflict();
        $this->deleteJson(self::API.'/'.$id, ['revision' => 3])->assertOk();
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'items');
        $this->assertNotNull(DB::table('partner_campaigns')->find($id)->deleted_at);
        $this->assertEmpty(C::offers(2));
        $this->assertSame(4, DB::table('panel_transactions')->where('type', 'campaign_reward')->count());
        C::settle($latePayment);
        C::settle($latePayment);
        $this->assertSame(5, DB::table('panel_transactions')->where('type', 'campaign_reward')->count());
        $this->getJson(self::API.'/report?campaign='.$id)->assertOk()->assertJsonPath('summary.spent', 1500000);
        $this->login(2);
        $this->getJson('/api/partner-campaigns')->assertOk()->assertJsonCount(4, 'rewards')->assertJsonCount(0, 'offers');
    }

    public function test_both_campaign_rewards_notify_linked_partners_even_with_legacy_flags_off(): void
    {
        DB::statement('create table panel_bot_settings (id integer primary key, enabled integer, bot_token text)');
        DB::table('panel_bot_settings')->insert(['id' => 1, 'enabled' => true]);
        config(['services.telegram.bot_token' => 'test-notification-token']);
        DB::table('panel_users')->where('id', 2)->update(['telegram_user_id' => '12345']);
        DB::table('partner_campaign_settings')->where('id', 1)->update(['notify' => false]);
        $charge = $this->campaign(['notify' => false]);
        $referral = $this->campaign([
            'kind' => 'referral', 'days' => 3, 'notify' => false,
            'steps' => [['min' => 2000000, 'value' => 300000]],
        ]);
        foreach ([$charge, $referral] as $id) {
            $rules = json_decode(DB::table('partner_campaigns')->find($id)->rules, true);
            $this->assertArrayNotHasKey('notify', $rules);
            $rules['notify'] = false;
            DB::table('partner_campaigns')->where('id', $id)->update(['rules' => json_encode($rules)]);
            DB::table('partner_campaign_periods')->where('campaign_id', $id)->update(['rules' => json_encode($rules)]);
        }
        C::settle($this->crypto());
        DB::table('panel_referrals')->insert(['referrer_id' => 2, 'referee_id' => 3, 'status' => 'approved', 'decided_at' => now()]);
        $this->transaction('account_purchase', 2000000);
        C::reconcile();
        C::reconcile();
        Http::assertSentCount(2);
        foreach (['هدیه شارژ کیف پول', 'پاداش معرفی نماینده جدید'] as $label) {
            Http::assertSent(fn ($request) => $request['chat_id'] === '12345' && str_contains($request['text'], $label));
        }
        $this->assertSame(2, DB::table('partner_campaign_rewards')->whereNotNull('notified_at')->count());
    }

    public function test_opening_legacy_campaigns_preserves_terms_for_earlier_events(): void
    {
        $charge = $this->campaign();
        $referral = $this->campaign([
            'kind' => 'referral', 'days' => 3,
            'starts_at' => now()->addDay()->format('Y-m-d H:i'),
            'ends_at' => now()->addDays(2)->format('Y-m-d H:i'),
            'steps' => [['min' => 2000000, 'value' => 300000]],
        ]);
        foreach ([$charge, $referral] as $id) {
            $rules = json_decode(DB::table('partner_campaigns')->find($id)->rules, true);
            $rules['partners'] = [2];
            DB::table('partner_campaigns')->where('id', $id)->update(['rules' => json_encode($rules)]);
            DB::table('partner_campaign_periods')->where('campaign_id', $id)->update(['rules' => json_encode($rules)]);
        }
        $earlier = now()->copy();
        $previousPayment = $this->crypto(3);
        $this->travel(2)->minutes();
        $migration = require database_path('migrations/2026_12_18_000001_open_partner_campaigns_to_all_partners.php');
        $migration->up();
        $migration->up();
        $this->assertCount(1, C::offers(2, $earlier));
        $this->assertEmpty(C::offers(3, $earlier));
        $this->assertCount(1, C::offers(3));
        $this->assertSame([$referral], array_column(C::offers(3, now()->addDay()), 'id'));
        $this->assertSame(3, DB::table('partner_campaign_periods')->count());
        $this->assertSame(3, (int) DB::table('partner_campaigns')->find($charge)->revision);
        C::settle($previousPayment);
        $this->assertSame(0, DB::table('partner_campaign_rewards')->count());
        C::settle($this->crypto(3));
        $this->assertSame(300000, (int) DB::table('panel_users')->find(3)->credit);
    }

    public function test_real_sms_and_receipt_paths_keep_principal_commission_and_skip_manual(): void
    {
        $this->campaign();
        DB::table('panel_users')->where('id', 2)->update(['referred_by_id' => 4, 'ref_commission_rate' => 10]);
        DB::table('panel_wallet_card_topups')->insert(['user_id' => 2, 'status' => 'pending', 'amount_irt' => 1000000, 'payable_amount_irt' => 1000456, 'created_at' => now()]);
        $sms = app(PanelWalletCardTopupApprovalService::class);
        $this->assertTrue($sms->approve(1, 'sms')['ok']);
        $this->assertFalse($sms->approve(1, 'sms')['ok']);
        $this->assertSame(1050000, (int) DB::table('panel_users')->find(2)->credit);
        $this->assertSame(100000, (int) DB::table('panel_users')->find(4)->credit);
        foreach (['card', 'manual'] as $method) {
            $id = DB::table('panel_wallet_receipts')->insertGetId(['user_id' => 2, 'amount' => 1000000, 'status' => 'submitted', 'method' => $method, 'created_at' => now()]);
            if ($method === 'card') {
                $this->transaction('wallet_topup_card', 1000000, 2, ['status' => 'pending', 'direction' => 'credit', 'reference_id' => $id, 'reference_type' => 'panel_wallet_receipt']);
            }
            $this->assertTrue(app(WalletReceiptService::class)->approve($id, 1, 1000000)['ok']);
        }
        $manual = DB::table('panel_wallet_receipts')->insertGetId([
            'user_id' => 2, 'amount' => 1000000, 'status' => 'verified',
            'method' => 'card', 'path' => 'manual://admin', 'created_at' => now(),
        ]);
        C::settle($this->transaction('wallet_topup_card', 1000000, 2, [
            'direction' => 'credit', 'reference_type' => 'panel_wallet_receipt', 'reference_id' => $manual,
        ]));
        C::settle($this->crypto());
        C::reconcile();
        $this->assertSame(3400000, (int) DB::table('panel_users')->find(2)->credit);
        $this->assertSame(3, DB::table('partner_campaign_rewards')->count());
        $this->assertStringContainsString('۵۰٬۰۰۰', PartnerCampaignBot::picker(2, 'card'));
        $this->assertStringContainsString('۵۰٬۰۰۰', PartnerCampaignBot::picker(2, 'crypto'));
        Http::assertNothingSent();
    }

    public function test_delayed_confirmation_pause_stale_update_and_retry(): void
    {
        $id = $this->campaign();
        $tx = $this->crypto();
        $this->travel(1)->minutes();
        $this->patchJson(self::API.'/'.$id, ['revision' => 2])->assertOk();
        $this->assertEmpty(C::offers(2));
        $this->patchJson(self::API.'/'.$id, ['revision' => 2])->assertStatus(409);
        $this->crypto();
        $this->travel(1)->minutes();
        $this->patchJson(self::API.'/'.$id, ['revision' => 3])->assertOk();
        C::reconcile();
        C::reconcile();
        $this->assertSame(300000, (int) DB::table('panel_users')->find(2)->credit);
        $this->assertSame($tx, (int) DB::table('partner_campaign_rewards')->value('source_id'));
        $this->assertCount(1, C::offers(2));
        $this->travel(2)->days();
        $this->getJson(self::API)->assertOk()->assertJsonPath('items.0.can_remove', true);
        $this->deleteJson(self::API.'/'.$id, ['revision' => 4])->assertOk();
        $this->getJson(self::API.'/report?campaign='.$id)->assertOk()->assertJsonPath('summary.spent', 300000);
    }

    public function test_approved_referrals_earn_once_after_real_sales_and_expiry_releases_funds(): void
    {
        $data = ['kind' => 'referral', 'days' => 3, 'steps' => [['min' => 2000000, 'value' => 300000], ['min' => 5000000, 'value' => 500000]]];
        $id = $this->campaign($data);
        foreach ([3, 4, 5] as $referee) {
            DB::table('panel_referrals')->insert(['referee_id' => $referee, 'referrer_id' => 2, 'status' => 'approved', 'decided_at' => now()]);
        }
        C::reconcile();
        C::enroll(1);
        $this->assertSame(3, DB::table('partner_campaign_entries')->count());
        $this->assertSame(2400000, (int) DB::table('partner_campaigns')->find($id)->reserved);
        $this->travel(1)->minutes();
        $this->patchJson(self::API.'/'.$id, ['revision' => 2])->assertOk();
        $this->deleteJson(self::API.'/'.$id, ['revision' => 3])->assertOk();
        $this->assertSame(2400000, (int) DB::table('partner_campaigns')->find($id)->reserved);
        $this->assertEmpty(C::offers(2));
        $this->transaction('account_purchase', 1000000);
        $this->transaction('account_purchase', 9000000, 3, ['status' => 'failed']);
        $this->transaction('traffic_purchase', 9000000);
        $this->transaction('account_purchase', 5000000, 3, ['plan_key_after' => 'test']);
        foreach (['reserved', 'cancelled'] as $state) {
            DB::table('speedbox_subscription_reservations')->insert(['transaction_id' => $this->transaction('account_extend', 4000000), 'state' => $state]);
        }
        C::reconcile();
        $this->assertSame(0, DB::table('partner_campaign_rewards')->count());
        DB::table('speedbox_subscription_reservations')->where('state', 'reserved')->update(['state' => 'activated', 'activated_at' => now()]);
        C::reconcile();
        C::reconcile();
        $this->assertSame(800000, (int) DB::table('panel_users')->find(2)->credit);
        $this->assertSame(2, DB::table('partner_campaign_rewards')->count());
        $this->assertSame(2, C::mine(2)['entries']->last()['done']);
        $this->assertSame(800000, (int) C::mine(2)['rewards']->sum('amount'));
        $this->travel(4)->days();
        $this->transaction('account_purchase', 5000000, 4);
        C::reconcile();
        $this->assertSame(0, (int) DB::table('partner_campaigns')->find($id)->reserved);
        $this->assertSame(800000, (int) DB::table('partner_campaigns')->find($id)->spent);
    }

    public function test_concurrent_processors_award_each_payment_once(): void
    {
        if (config('database.connections.sqlite.database') === ':memory:') {
            $this->markTestSkipped('Run with a disposable SQLite file for the worker test.');
        }
        $this->campaign();
        $a = $this->crypto(2);
        $b = $this->crypto(3);
        $workers = [];
        $code = <<<'WORKER'
            require 'vendor/autoload.php';
            $app=require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if(!app()->environment('testing')||config('database.default')!=='sqlite')exit(2);
            while(microtime(true)<$argv[2])usleep(500);
            App\Services\Growth\PartnerCampaigns::settle((int)$argv[1]);
        WORKER;
        $time = microtime(true) + 1;
        foreach ([$a, $b, $a, $b] as $tx) {
            $proc = new \Symfony\Component\Process\Process([PHP_BINARY, '-c', php_ini_loaded_file(), '-r', $code, (string) $tx, (string) $time], base_path(), ['APP_ENV' => 'testing']);
            $proc->start();
            $workers[] = $proc;
        }
        foreach ($workers as $worker) {
            $worker->wait();
            $this->assertTrue($worker->isSuccessful(),$worker->getOutput().$worker->getErrorOutput());
        }
        $this->assertSame(600000,(int) DB::table('panel_users')->sum('credit'));
        $this->assertSame(2,DB::table('partner_campaign_rewards')->count());
        $this->assertSame(600000,(int) DB::table('partner_campaigns')->value('spent'));
    }

    public function test_league_privacy_badges_pauses_and_atomic_payment(): void
    {
        $this->freezeSecond();
        $rules=['kind'=>'league','mode'=>'total','partners'=>[2,3],'prizes'=>[500000,200000]];
        $this->postJson(self::API,$this->rules(['mode'=>'customers']+$rules))->assertUnprocessable();
        $id=$this->campaign($rules);
        $api=self::API.'/'.$id;
        $this->transaction('account_purchase',300000,2);
        $this->transaction('account_extend',100000,3);
        $this->transaction('account_extend',50000,4);
        $this->transaction('account_extend',900000,3,['meta'=>'{"refunded":true}']);
        $this->login(4);
        $this->getJson('/api/partner-campaigns?menu=1')->assertOk()->assertJsonCount(1,'unread');
        $this->login(2);
        $this->getJson('/api/partner-campaigns?menu=1')->assertOk()->assertJsonPath('unread.0',$id);
        $this->getJson('/api/partner-campaigns')->assertOk()->assertJsonPath('offers.0.standing.rank',1)
            ->assertJsonMissingPath('offers.0.partners')->assertJsonMissingPath('offers.0.standing.code')->assertDontSee('R3');
        $this->postJson('/api/partner-campaigns/seen',['ids'=>[$id]])->assertOk();
        $this->getJson('/api/partner-campaigns?menu=1')->assertJsonCount(0,'unread');
        $this->postJson($api.'/pay')->assertForbidden();
        $this->login(1);
        $this->postJson($api.'/pay')->assertUnprocessable();
        $this->travel(1)->minutes();
        $this->patchJson($api,['revision'=>2])->assertOk();
        $this->postJson(self::API,$this->rules(['id'=>$id,'revision'=>3]+$rules))->assertStatus(409);
        $this->transaction('account_purchase',700000,3);
        $this->travel(1)->minutes();
        $this->patchJson($api,['revision'=>3])->assertOk();
        $this->travel(2)->days();
        $report=$this->getJson(self::API.'/report?campaign='.$id)->assertOk()->assertJsonPath('sales',450000)->assertJsonPath('participants',3);
        $this->postJson($api.'/pay',['digest'=>'outdated'])->assertStatus(409);
        $pay=['digest'=>$report->json('digest')];
        $this->postJson($api.'/pay',$pay)->assertOk();
        $this->postJson($api.'/pay',$pay)->assertStatus(409);
        $this->assertDatabaseHas('panel_users',['id'=>2,'credit'=>500000]);
        $this->assertDatabaseHas('panel_users',['id'=>3,'credit'=>200000]);
        $this->assertSame(2,DB::table('panel_transactions')->where('type','league_prize')->count());
        $this->login(2);
        $this->getJson('/api/partner-campaigns')->assertJsonPath('rewards.0.method','league')->assertJsonCount(0,'offers');
    }

    public function test_growth_access_is_scheduled_and_uses_the_immediate_equal_period(): void
    {
        $this->freezeSecond();
        $start=now()->addHour()->startOfMinute();
        $id=$this->campaign(['kind'=>'league','mode'=>'growth','min'=>100000,'partners'=>[],'prizes'=>[500000],
            'starts_at'=>$start->format('Y-m-d H:i'),'ends_at'=>$start->copy()->addDays(2)->format('Y-m-d H:i')]);
        $this->transaction('account_purchase',100000,2,['created_at'=>$start->copy()->subDays(2)]);
        $this->transaction('account_purchase',500000,2,['created_at'=>$start->copy()->subDays(2)->subSecond()]);
        $this->login(2);
        $this->getJson('/api/partner-campaigns?menu=1')->assertJsonCount(0,'unread');
        $this->travelTo($start);
        $this->transaction('account_extend',150000,2);
        $this->getJson('/api/partner-campaigns?menu=1')->assertJsonPath('unread.0',$id);
        $this->getJson('/api/partner-campaigns')->assertOk()->assertJsonPath('offers.0.standing.score',50);
        $this->login(3);
        $this->getJson('/api/partner-campaigns?menu=1')->assertJsonCount(0,'unread');
        $this->getJson('/api/partner-campaigns')->assertJsonCount(0,'offers');
        $this->login(1);
        $this->travel(3)->days();
        $this->getJson(self::API)->assertJsonPath('items.0.status','پایان یافته');
    }
}
