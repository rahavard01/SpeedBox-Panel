<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserBotSession;
use App\Models\UserBotSetting;
use App\Services\Growth\Campaigns;
use App\Services\Growth\ContestBot;
use App\Services\Growth\FriendContest;
use App\Services\Growth\Gifts;
use App\Services\Growth\MonthlyLeague;
use App\Services\Growth\Tools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GrowthToolsTest extends TestCase
{
    private $b;

    private $s;

    private $purchase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 123]])]);
        cache()->put('speedbox:setting:v2:subscribe_url', ['value' => 'https://example.test']);
        $root = base_path();
        foreach ([
            'panel_user_tariff_prices' => 'panel_user_id integer, tariff_group_id integer, plan_key, price integer',
            'panel_users' => 'enable_personalized_price integer, email,code, role, name, banned, partner_plan_type, credit integer, referred_by_id, ref_commission_rate, partner_code_locked',
            'panel_plan' => 'default_price, plan_key, tariff_group_id integer, v2_plan_id integer, enable integer, device_limit',
            'panel_tariff_groups' => 'name, group_type, enable integer, is_default integer',
            'user_bot_plans' => 'setting_id integer, plan_key, price integer, is_enabled integer, title',
            'user_bot_settings' => 'support_username,force_channel_join_enabled,force_channel_join_chat,webhook_secret,activation_state, bot_username, owner_id integer, owner_type, bot_token, is_enabled, active_users_only, owner_telegram_chat_id',
            'user_bot_sessions' => 'setting_id integer, telegram_username,telegram_user_id text, telegram_chat_id text, is_logged_in,account_email,account_sub_link,account_snapshot,state,state_data,created_at,updated_at',
            'user_bot_accounts' => 'session_id integer, user_id integer, account_sub_link, alias',
            'user_bot_orders' => 'setting_id integer, session_id integer, order_type, status, plan_key, payment_confirmed_at, amount integer, target_user_id integer, account_email, requested_email, offer_id, approved_at, created_at, updated_at, payload, traffic_gb, card_sms_match_key,card_sms_expires_at, offer_receipt_deadline, crypto_expires_at',
            'panel_transactions' => 'status,type,reference_type,reference_id,actor,performed_by_id,performed_by_role,meta,created_at,updated_at,quantity,amount integer,balance_before,balance_after,direction,currency,panel_user_id integer,plan_key_after,plan_key_before,idempotency_key',
            'v2_plan' => 'service_type,capacity_limit,transfer_enable,device_limit,reset_traffic_method',
            'v2_user' => 'email,password,uuid,token,plan_id,account_plan_name,account_group_type,account_tariff_group_id,account_plan_key,u,d,t,transfer_enable,device_limit,speed_limit,group_id,banned,remind_traffic,remind_expire,expired_at,created_at,updated_at,account_reset_traffic_method,next_reset_at,last_reset_at,reset_count,service_type,wireguard_instance_id,subscription_generation integer',
            'speedbox_subscription_reservations' => 'reserved_user_id integer, user_id integer, bot_order_id integer, activated_at,transaction_id integer,state, snapshot, trigger_on_quota',
        ] as $t => $columns) {
            DB::statement("create table $t (id integer primary key autoincrement,$columns)");
        }
        $migration = require $root.'/database/migrations/2026_12_16_000001_growth_gifts.php';
        $migration->up();
        $upgrade = require $root.'/database/migrations/2026_12_16_000005_bot_growth.php';
        DB::table('growth_campaigns')->insert(['id' => 99, 'title' => 'legacy', 'active' => 1, 'rules' => '{}', 'starts' => 1, 'ends' => 2]);
        $upgrade->up();
        DB::table('growth_campaigns')->delete();
        DB::table('growth_settings')->update(['costs' => json_encode(['hold' => 0] + Campaigns::costs())]);
        DB::table('panel_users')->insert(['id' => 1, 'email' => 'owner@test', 'code' => 'speed', 'role' => 2, 'banned' => 0, 'partner_plan_type' => 'both', 'credit' => 50000, 'name' => 'A', 'referred_by_id' => 2, 'ref_commission_rate' => 10]);
        DB::table('user_bot_settings')->insert(['id' => 1, 'bot_username' => 'speedbot', 'activation_state' => 'activated', 'owner_type' => 'partner', 'owner_id' => 1, 'bot_token' => 'test', 'is_enabled' => 1, 'active_users_only' => 0]);
        DB::table('panel_tariff_groups')->insert(['id' => 1, 'name' => 'A', 'enable' => 1, 'is_default' => 1, 'group_type' => 'volume']);
        DB::table('panel_plan')->insert(['default_price' => 3000, 'id' => 1, 'plan_key' => 'volume_gig', 'tariff_group_id' => 1, 'v2_plan_id' => 1, 'enable' => 1]);
        DB::table('v2_plan')->insert(['id' => 1, 'service_type' => 'v2ray', 'transfer_enable' => 50, 'device_limit' => 4]);
        DB::table('user_bot_plans')->insert(['id' => 1, 'setting_id' => 1, 'plan_key' => '1_volume_gig', 'price' => 5000, 'is_enabled' => 1, 'title' => 'test volume']);
        foreach ([1, 2, 3] as $i) {
            DB::table('user_bot_sessions')->insert(['id' => $i, 'setting_id' => 1, 'telegram_user_id' => 100 + $i, 'telegram_chat_id' => 100 + $i, 'is_logged_in' => $i === 1 ? 1 : 0]);
        }
        DB::table('v2_user')->insert(['id' => 1, 'email' => 'a@speed.com', 'token' => str_repeat('a', 32), 'plan_id' => 1, 'transfer_enable' => 30 * Campaigns::GB, 'u' => 0, 'd' => 0, 'service_type' => 'v2ray', 'account_reset_traffic_method' => 2]);
        DB::table('user_bot_accounts')->insert(['session_id' => 1, 'user_id' => 1, 'account_sub_link' => 'https://example.test/s/'.str_repeat('a', 32)]);
        $purchase = ['setting_id' => 1, 'session_id' => 1, 'order_type' => 'buy_account', 'status' => 'done', 'payment_confirmed_at' => now(), 'approved_at' => now(), 'created_at' => now(), 'amount' => 150000, 'target_user_id' => 1, 'plan_key' => '1_volume_gig', 'traffic_gb' => 30];
        DB::table('user_bot_orders')->insert($purchase);
        $rules = ['service' => 'v2ray', 'plans' => [1], 'count' => 2, 'direct' => true, 'all_partners' => true, 'percent' => 50, 'cap' => 6, 'reward' => 2, 'dns_reward' => 2, 'hours' => 24, 'mb' => 512, 'link_hours' => 72, 'days' => 7, 'hold' => 0, 'minimum' => 30];
        DB::table('growth_campaigns')->insert(['id' => 1, 'setting_id' => 1, 'owner_id' => 1, 'title' => 'Test', 'rules' => json_encode($rules), 'starts' => time() - 60, 'ends' => time() + 86400]);
        DB::table('panel_users')->insert(['id' => 9, 'email' => 'admin@example.test', 'code' => 'admin', 'role' => 1, 'banned' => 0]);
        DB::table('v2_user')->where('id', 1)->update(['expired_at' => time() + 86400, 'account_tariff_group_id' => 1, 'account_plan_key' => 'volume_gig', 'account_group_type' => 'volume', 'banned' => 0]);
        DB::table('growth_campaigns')->update(['active' => 1]);
        (require database_path('migrations/2026_12_17_000002_growth_tools.php'))->up();
        (require database_path('migrations/2026_12_18_000002_friend_contests.php'))->up();
        (require database_path('migrations/2026_12_18_000003_contest_participants.php'))->up();
        (require database_path('migrations/2026_12_18_000004_scope_gifts_and_contest_links.php'))->up();
        (require database_path('migrations/2026_12_18_000005_referral_rewards.php'))->up();
        $this->b = UserBotSetting::find(1);
        $this->s = UserBotSession::find(1);
        $this->purchase = $purchase;
    }

    private function enable($kind, $values = [])
    {
        Sanctum::actingAs(User::findOrFail(9));
        $path = '/api/growth-tools/'.$kind;
        $m = $this->getJson($path)->assertOk()->json();
        $rules = $values + $m['rules'];
        $this->postJson($path, ['action' => 'save', 'rules' => $rules, 'enabled' => true, 'version' => 0])->assertOk();
        Sanctum::actingAs(User::findOrFail(1));
        return $this->getJson($path)->assertOk()->json();
    }

    public function test_retired_connection_check_is_unavailable_with_legacy_settings(): void
    {
        foreach ([0, 1] as $owner) {
            DB::table('growth_tools')->insert(['kind' => 'check', 'owner' => $owner, 'enabled' => true,
                'rules' => '{"trial":true}', 'version' => 1, 'since' => time()]);
        }
        Sanctum::actingAs(User::findOrFail(9));
        $this->assertNotContains('check', $this->getJson('/api/growth-tools')->assertOk()->json('kinds'));
        $this->getJson('/api/growth-tools/check')->assertNotFound();
        $this->postJson('/api/growth-tools/check', ['action' => 'save', 'version' => 1])->assertNotFound();
        Sanctum::actingAs(User::findOrFail(1));
        $this->assertNotContains('check', $this->getJson('/api/growth-tools')->assertOk()->json('kinds'));
        $this->assertNull(Tools::active('check', 1));
        $this->get('/check/old-link')->assertNotFound();
        $this->get('/check/old-link/sample')->assertNotFound();
        $this->postJson('/check/old-link/start')->assertNotFound();
        $this->postJson('/check/old-link/finish')->assertNotFound();
    }

    public function test_retired_referral_tools_are_unavailable_with_legacy_settings(): void
    {
        $retired = ['club', 'career'];
        foreach ($retired as $kind) {
            foreach ([0, 1] as $owner) {
                DB::table('growth_tools')->insert(['kind' => $kind, 'owner' => $owner, 'enabled' => true,
                    'rules' => '{}', 'version' => 1, 'since' => time()]);
            }
        }

        foreach ([9, 1] as $userId) {
            Sanctum::actingAs(User::findOrFail($userId));
            $kinds = $this->getJson('/api/growth-tools')->assertOk()->json('kinds');
            foreach ($retired as $kind) {
                $this->assertNotContains($kind, $kinds);
                $this->getJson('/api/growth-tools/'.$kind)->assertNotFound();
                $this->postJson('/api/growth-tools/'.$kind, ['action' => 'opt', 'version' => 1])->assertNotFound();
                $this->assertNull(Tools::active($kind, 1));
            }
        }

        $this->get('/apply/1')->assertNotFound();
        $this->postJson('/apply/1')->assertNotFound();
    }

    private function rewardCampaign(string $criterion = 'purchase'): object
    {
        Sanctum::actingAs(User::findOrFail(1));
        $this->postJson('/api/growth', [
            'kind'=>'contest', 'mode'=>'reward', 'criterion'=>$criterion, 'reward'=>2, 'dns_reward'=>3,
            'starts_at'=>now('Asia/Tehran')->subHour()->format('Y-m-d H:i'),
            'ends_at'=>now('Asia/Tehran')->addDay()->format('Y-m-d H:i'),
        ])->assertOk();
        $id = DB::table('growth_campaigns')->max('id');
        $this->patchJson('/api/growth/'.$id, ['version'=>1,'active'=>true,'revision'=>1])->assertOk();
        $this->b->refresh();
        $c = FriendContest::live($this->b);
        $this->assertSame($id, $c->id);
        $this->assertArrayNotHasKey('prizes', Campaigns::rules($c));
        $api = new \App\Services\UserBot\UserBotTelegram('test');
        ContestBot::show($api, $this->b, $this->s);
        ContestBot::show($api, $this->b, $this->s, 'share');
        ContestBot::show($api, $this->b, $this->s, 'conditions');
        $this->assertDatabaseHas('growth_contest_links', ['campaign_id'=>$id,'sender'=>101,'account_id'=>1]);
        return $c;
    }

    public function test_reward_bot_keyboard_share_and_terms_are_scoped_to_the_active_campaign(): void
    {
        $c = $this->rewardCampaign();
        DB::table('user_bot_settings')->update(['webhook_secret'=>'testreward']);
        $hook = '/api/user-bot/webhook/partner/1/testreward';
        foreach ([ContestBot::MENU,ContestBot::SHARE,ContestBot::TERMS] as $button) {
            $this->postJson($hook,['message'=>['chat'=>['type'=>'private','id'=>101],'from'=>['id'=>101],'text'=>$button]])->assertOk();
        }
        $messages = Http::recorded()->pluck(0)->map(fn ($r) => $r->data())->take(-3)->values();
        $this->assertStringContainsString('پاداش هر دعوت موفق',$messages[0]['text']);
        $this->assertStringNotContainsString('رتبه',$messages[0]['text']);
        $keyboard=$messages[0]['reply_markup'];
        if (is_string($keyboard)) $keyboard=json_decode($keyboard,true);
        $this->assertSame([[ContestBot::SHARE],[ContestBot::TERMS],[\App\Services\UserBot\BotAccounts::BACK]],$keyboard['keyboard']);
        $this->assertStringContainsString(FriendContest::token($c,101),$messages[1]['text']);
        $this->assertStringContainsString('اولین خرید موفق',$messages[2]['text']);
        $this->assertSame([],ContestBot::rows($this->b,UserBotSession::find(2)));
        $this->assertDatabaseCount('growth_contest_participants',0);
    }

    public function test_reward_purchase_is_once_per_friend_without_trial_or_rank(): void
    {
        $c = $this->rewardCampaign();
        $other = $this->contest();
        $this->patchJson('/api/growth/'.$other, ['version'=>1,'active'=>true,'revision'=>1])->assertStatus(422);
        $this->getJson("/api/growth/{$c->id}/results")->assertStatus(422);
        $worker = app(\App\Services\Growth\GiftSettlement::class);
        foreach ([800,801] as $chat) {
            $s = UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>$chat,'telegram_chat_id'=>$chat]);
            FriendContest::enter($this->b, $s, FriendContest::token($c, 101), null);
            $sale = ['session_id'=>$s->id, 'payment_confirmed_at'=>now(), 'approved_at'=>now()] + $this->purchase;
            foreach ([['setting_id'=>2], ['order_type'=>'renew_account'], ['order_type'=>'buy_traffic'], ['amount'=>0]] as $invalid) {
                DB::table('user_bot_orders')->insert($invalid + $sale);
            }
            FriendContest::purchased(1, $s->id);
            $this->assertDatabaseHas('growth_contest_entries', ['recipient'=>$chat,'verified_at'=>null]);
            DB::table('user_bot_orders')->insert($sale);
            FriendContest::purchased(1, $s->id);
            FriendContest::purchased(1, $s->id);
            $worker->run();
            $worker->run();
        }
        $this->assertDatabaseCount('growth_gifts', 2);
        $this->assertDatabaseCount('growth_contest_prizes', 0);
        $this->assertDatabaseHas('growth_contest_participants', ['sender'=>101,'end_due'=>null,'progress_due'=>null]);
        $this->assertDatabaseHas('v2_user', ['id'=>1,'transfer_enable'=>34*Campaigns::GB]);
        $this->assertDatabaseHas('panel_users', ['id'=>1,'credit'=>38000]);
        $this->assertSame(2, DB::table('panel_transactions')->where('type','gift_reward')->count());
        $today = now('Asia/Tehran')->format('Y-m-d');
        $report = "/api/growth/report?from=$today&to=$today&kind=";
        $this->getJson($report.'reward')->assertOk()->assertJsonPath('stats.ref_paid',2)
            ->assertJsonPath('stats.ref_verified',2)->assertJsonPath('stats.ref_gb',4)->assertJsonPath('stats.ref_cost',12000);
        $this->getJson($report.'friends')->assertOk()->assertJsonPath('stats.invites',0);
        $this->getJson($report.'all')->assertOk()->assertJsonPath('stats.verified',0)->assertJsonPath('stats.ref_paid',2);
        $this->assertSame(2, collect($this->getJson('/api/growth')->json('items'))->firstWhere('id',$c->id)['stats']['ref_paid']);
    }

    public function test_reward_survives_logout_wallet_shortfall_and_manual_account_selection(): void
    {
        $c = $this->rewardCampaign();
        DB::table('user_bot_sessions')->where('id',1)->update(['is_logged_in'=>0]);
        DB::table('user_bot_accounts')->delete();
        DB::table('panel_users')->where('id',1)->update(['credit'=>10]);
        $s = UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>804,'telegram_chat_id'=>804]);
        FriendContest::enter($this->b,$s,FriendContest::token($c,101),null);
        DB::table('user_bot_orders')->insert(['session_id'=>$s->id,'payment_confirmed_at'=>now(),'approved_at'=>now()] + $this->purchase);
        // Simulate a missed post-commit callback.
        DB::table('growth_contest_entries')->update(['reward_due'=>time()-1]);
        $worker = app(\App\Services\Growth\GiftSettlement::class);
        $worker->run();
        $this->assertDatabaseHas('growth_gifts',['state'=>'pending','release_at'=>null]);
        $this->assertDatabaseCount('panel_transactions',0);
        DB::table('panel_users')->where('id',1)->update(['credit'=>50000]);
        DB::table('growth_gifts')->update(['next_check'=>time()-1]);
        $worker->run();
        $gift = DB::table('growth_gifts')->first();
        $this->assertSame('ready',$gift->state);
        $this->assertTrue(json_decode($gift->snapshot,true)['awaiting_account']);
        DB::table('user_bot_sessions')->where('id',1)->update(['is_logged_in'=>1]);
        DB::table('v2_user')->insert(['id'=>2,'token'=>str_repeat('b',32),'email'=>'b@speed.com']+(array)DB::table('v2_user')->find(1));
        DB::table('user_bot_orders')->insert(['target_user_id'=>2]+$this->purchase);
        foreach ([1=>'a',2=>'b'] as $id=>$token) {
            DB::table('user_bot_accounts')->insert(['session_id'=>1,'user_id'=>$id,'account_sub_link'=>'https://example.test/s/'.str_repeat($token,32)]);
        }
        DB::table('growth_gifts')->update(['next_check'=>time()-1]);
        $worker->run();
        $this->assertDatabaseHas('growth_gifts',['state'=>'ready']);
        $worker->claim($this->b,$this->s->fresh(),$gift->id,2);
        $worker->run();
        $this->assertDatabaseHas('v2_user',['id'=>1,'transfer_enable'=>30*Campaigns::GB]);
        $this->assertDatabaseHas('v2_user',['id'=>2,'transfer_enable'=>32*Campaigns::GB]);
        $this->assertDatabaseHas('panel_users',['id'=>1,'credit'=>44000]);
        $this->assertDatabaseCount('panel_transactions',1);
        $this->expectException(\DomainException::class);
        $worker->claim($this->b,$this->s,$gift->id,1);
    }

    public function test_reward_refunded_before_credit_is_void_and_never_debited(): void
    {
        $c=$this->rewardCampaign();
        $s=UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>806,'telegram_chat_id'=>806]);
        FriendContest::enter($this->b,$s,FriendContest::token($c,101),null);
        $id=DB::table('user_bot_orders')->insertGetId(['session_id'=>$s->id,'payment_confirmed_at'=>now(),'approved_at'=>now()] + $this->purchase);
        FriendContest::purchased(1,$s->id);
        DB::table('user_bot_orders')->where('id',$id)->update(['payload'=>'{"refunded":true}']);
        app(\App\Services\Growth\GiftSettlement::class)->run();
        $this->assertDatabaseHas('growth_gifts',['state'=>'void','spent'=>0]);
        $this->assertDatabaseHas('growth_contest_entries',['recipient'=>806,'verified_at'=>null]);
        FriendContest::purchased(1,$s->id);
        $this->assertDatabaseCount('growth_gifts',1);
        $this->assertDatabaseCount('panel_transactions',0);
        $this->assertDatabaseHas('panel_users',['id'=>1,'credit'=>50000]);
    }

    public function test_reward_dns_uses_days_and_the_tariff_of_the_sender(): void
    {
        DB::table('panel_tariff_groups')->update(['group_type'=>'time']);
        DB::table('panel_plan')->update(['plan_key'=>'1m','default_price'=>30000]);
        DB::statement('create table speedbox_smart_dns_instances (id integer primary key, enabled integer, status, last_synced_at)');
        DB::statement('alter table v2_plan add column smart_dns_instance_id integer');
        DB::table('speedbox_smart_dns_instances')->insert(['id'=>1,'enabled'=>1,'status'=>'ready','last_synced_at'=>now()]);
        DB::table('v2_plan')->update(['service_type'=>'smartdns','smart_dns_instance_id'=>1]);
        DB::table('user_bot_plans')->update(['plan_key'=>'1_1m','title'=>'DNS']);
        $expiry=time()+864000;
        DB::table('v2_user')->update(['service_type'=>'smartdns','account_group_type'=>'time','account_plan_key'=>'1m','expired_at'=>$expiry]);
        $c=$this->rewardCampaign();
        $s=UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>805,'telegram_chat_id'=>805]);
        FriendContest::enter($this->b,$s,FriendContest::token($c,101),null);
        DB::table('user_bot_orders')->insert(['session_id'=>$s->id,'payment_confirmed_at'=>now(),'approved_at'=>now()] + $this->purchase);
        FriendContest::purchased(1,$s->id);
        app(\App\Services\Growth\GiftSettlement::class)->run();
        $this->assertDatabaseHas('growth_gifts',['state'=>'claimed','granted'=>0,'dns_days'=>3]);
        $this->assertDatabaseHas('v2_user',['id'=>1,'expired_at'=>$expiry+3*86400]);
        $this->assertDatabaseHas('panel_users',['id'=>1,'credit'=>47000]);
    }

    public function test_reward_join_rechecks_after_close_and_retries_unknown_membership(): void
    {
        DB::table('user_bot_settings')->update(['force_channel_join_enabled'=>1,'force_channel_join_chat'=>'@demo']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        $outage = true;
        Http::fake(function ($request) use (&$outage) {
            if (str_ends_with($request->url(), '/getMe')) return Http::response(['ok'=>true,'result'=>['id'=>77]]);
            if (str_ends_with($request->url(), '/getChatMember')) {
                if ($request['user_id']==77) return Http::response(['ok'=>true,'result'=>['status'=>'administrator']]);
                if ($outage) return Http::response(['ok'=>false], 503);
                return Http::response(['ok'=>true,'result'=>['status'=>$request['user_id']==800?'member':'left']]);
            }
            return Http::response(['ok'=>true,'result'=>['message_id'=>1]]);
        });
        $c = $this->rewardCampaign('join');
        $token = FriendContest::token($c,101);
        foreach ([800,801,802] as $chat) {
            $s = UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>$chat,'telegram_chat_id'=>$chat]);
            FriendContest::enter($this->b,$s,$token,$chat===802);
            FriendContest::joined($this->b,$s);
            FriendContest::joined($this->b,$s);
        }
        $this->assertDatabaseCount('growth_contest_entries',2);
        $worker = app(\App\Services\Growth\GiftSettlement::class);
        $worker->run();
        $this->assertDatabaseCount('growth_gifts',0);
        DB::table('growth_campaigns')->where('id',$c->id)->update(['ends'=>time()-1]);
        DB::table('growth_contest_entries')->update(['joined_at'=>time()-86401,'reward_due'=>time()-1]);
        $worker->run();
        $this->assertDatabaseCount('growth_gifts',0);
        $outage = false;
        DB::table('growth_contest_entries')->update(['reward_due'=>time()-1]);
        $worker->run();
        $worker->run();
        $this->assertDatabaseHas('growth_contest_entries',['recipient'=>801,'verified_at'=>null,'reward_due'=>null]);
        $this->assertDatabaseCount('growth_gifts',1);
        $this->assertDatabaseHas('growth_gifts',['state'=>'claimed','granted'=>2,'trial_id'=>null]);
        $this->assertDatabaseHas('panel_users',['id'=>1,'credit'=>44000]);
        $this->assertSame([],ContestBot::rows($this->b,$this->s));
        $this->assertSame(0,DB::table('growth_contest_entries')->whereNotNull('reward_due')->count());
    }

    private function contest(string $criterion = 'purchase'): int
    {
        Sanctum::actingAs(User::findOrFail(1));
        DB::table('user_bot_settings')->update(['support_username'=>'support_test', 'webhook_secret'=>'demo']);
        $this->postJson('/api/growth', [
            'kind'=>'contest', 'criterion'=>$criterion, 'threshold'=>2, 'prizes'=>[500000,300000,100000],
            'starts_at'=>now('Asia/Tehran')->subHour()->format('Y-m-d H:i'),
            'ends_at'=>now('Asia/Tehran')->addDay()->format('Y-m-d H:i'),
        ])->assertOk();
        return DB::table('growth_campaigns')->max('id');
    }

    public function test_contest_join_requires_a_new_member_and_credits_only_once(): void
    {
        $id = $this->contest('join');
        $activate = ['version'=>1,'active'=>true,'revision'=>1];
        $this->patchJson('/api/growth/'.$id, $activate)->assertStatus(422);
        DB::table('user_bot_settings')->update(['force_channel_join_enabled'=>1,'force_channel_join_chat'=>'@demo']);
        $member = false;
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function ($request) use (&$member) {
            if (str_ends_with($request->url(), '/getMe')) {
                return Http::response(['ok'=>true,'result'=>['id'=>77]]);
            }
            $status = ($request['user_id'] ?? '') == 77 ? 'administrator' : ($member ? 'member' : 'left');
            return Http::response(['ok'=>true,'result'=>['status'=>$status,'message_id'=>1]]);
        });
        $this->patchJson('/api/growth/'.$id, $activate)->assertOk();
        $bot = $this->b->fresh();
        $campaign = FriendContest::live($bot);
        $this->assertSame([$id], [$campaign->id]);
        $this->assertNotContains($id, Campaigns::live($bot)->pluck('id')->all());
        $hook = '/api/user-bot/webhook/partner/1/demo';
        $token = FriendContest::token($campaign, 101);
        $message = ['chat'=>['type'=>'private','id'=>800], 'from'=>['id'=>800], 'text'=>'/start '.$token];
        $this->postJson($hook, ['message'=>$message])->assertOk();
        $this->assertDatabaseHas('growth_contest_entries', ['sender'=>101,'recipient'=>800,'verified_at'=>null]);
        $member = true;
        $message['chat']['id'] = $message['from']['id'] = 801;
        $this->postJson($hook, ['message'=>$message])->assertOk();
        $this->assertDatabaseCount('growth_contest_entries', 1);
        $callback = ['callback_query'=>['id'=>'join','from'=>['id'=>800], 'data'=>'userbot_check_join',
            'message'=>['chat'=>['type'=>'private','id'=>800]]]];
        $this->postJson($hook, $callback)->assertOk();
        $this->postJson($hook, $callback)->assertOk();
        $this->assertSame(1, DB::table('growth_contest_entries')->whereNotNull('verified_at')->count());
        $this->postJson($hook, ['message'=>['chat'=>['type'=>'private','id'=>101],'from'=>['id'=>101],'text'=>ContestBot::MENU]])->assertOk();
        Http::assertSent(fn ($req) => str_contains($req['text'] ?? '', 'دعوت‌های موفق: <b>۱</b>')
            && str_contains($req['text'], 'معیار دعوت موفق: تأیید عضویت در کانال')
            && str_contains($req['text'], 'حداقل دعوت برای شرکت در مسابقه: ۲')
            && !str_contains($req['text'], 'در صورت برابری تعداد دعوت‌های موفق')
            && !str_contains($req['text'], 'رتبه فعلی شما')
            && !str_contains($req['text'], '۱ از ۲') && str_contains($req['text'], $token));
    }

    public function test_first_paid_purchase_winners_cutoff_tie_notifications_and_delivery(): void
    {
        $id = $this->contest();
        $this->patchJson('/api/growth/'.$id, ['version'=>1,'active'=>true,'revision'=>1])->assertOk();
        $campaign = FriendContest::live($this->b);
        $this->assertSame('contest', $this->getJson('/api/growth')->assertOk()->json('items.0.kind'));
        $rules = Campaigns::rules($campaign);
        $rules['periods'] = [[time()-3600, null]];
        DB::table('growth_campaigns')->where('id',$id)->update(['starts'=>time()-3600,'rules'=>json_encode($rules)]);
        foreach ([2,3] as $user) {
            $token=str_repeat((string)$user,32);
            DB::table('v2_user')->insert(['id'=>$user,'email'=>'u'.$user.'@speed.com','token'=>$token,'plan_id'=>1,'service_type'=>'v2ray']);
            DB::table('user_bot_accounts')->insert(['session_id'=>$user,'user_id'=>$user,'account_sub_link'=>'https://example.test/s/'.$token]);
            DB::table('user_bot_sessions')->where('id',$user)->update(['is_logged_in'=>1]);
            DB::table('user_bot_orders')->insert(['session_id'=>$user,'target_user_id'=>$user]+$this->purchase);
        }
        $base = now()->subMinutes(3);
        foreach ([101,102,102,101,103] as $index=>$sender) {
            $chat = 900+$index;
            $session = UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>$chat,'telegram_chat_id'=>$chat]);
            FriendContest::enter($this->b, $session, FriendContest::token($campaign, $sender), null);
            DB::table('growth_contest_entries')->where('recipient', $chat)->update(['created_at'=>now()->subMinutes(5)]);
            $purchase = ['session_id'=>$session->id, 'payment_confirmed_at'=>$base, 'approved_at'=>now()] + $this->purchase;
            DB::table('user_bot_orders')->insert(['amount'=>0] + $purchase);
            DB::table('user_bot_orders')->insert(['status'=>'failed'] + $purchase);
            DB::table('user_bot_orders')->insert(['order_type'=>'renew_account'] + $purchase);
            FriendContest::purchased(1, $session->id);
            $this->assertNull(DB::table('growth_contest_entries')->where('recipient', $chat)->value('verified_at'));
            $sale = DB::table('user_bot_orders')->insertGetId(['approved_at'=>$base->copy()->addSeconds($index)] + $purchase);
            FriendContest::purchased(1, $session->id);
            DB::table('user_bot_orders')->insert($purchase);
            FriendContest::purchased(1, $session->id);
            $this->assertEquals($sale, DB::table('growth_contest_entries')->where('recipient', $chat)->value('order_id'));
        }
        ContestBot::show(new \App\Services\UserBot\UserBotTelegram('test'), $this->b, $this->s);
        Http::assertSent(fn ($req) => str_contains($req['text'] ?? '', 'رتبه فعلی شما: <b>۲</b>')
            && str_contains($req['text'], 'معیار دعوت موفق: اولین خرید موفق')
            && str_contains($req['text'], 'دعوت‌های موفق: <b>۲</b>'));
        $url = '/api/growth/'.$id.'/results';
        $results = $this->getJson($url)->assertOk()->json();
        $this->assertCount(2, $results['leaders']);
        $this->assertEquals(102, $results['leaders'][0]['sender']);
        $confirm = ['action'=>'finalize', 'revision'=>2, 'digest'=>$results['digest']];
        $this->postJson($url, $confirm)->assertStatus(422);
        DB::table('growth_campaigns')->where('id',$id)->update(['ends'=>time()-1]);
        $this->postJson($url, ['digest'=>str_repeat('a', 64)] + $confirm)->assertStatus(409);
        $this->assertDatabaseCount('growth_contest_prizes', 0);
        $this->postJson($url, $confirm)->assertOk();
        $this->postJson($url, $confirm)->assertStatus(409);
        $this->assertDatabaseCount('growth_contest_prizes', 2);
        $this->deleteJson('/api/growth/'.$id, ['revision'=>3])->assertStatus(422);
        $this->getJson('/api/growth')->assertOk()->assertJsonPath('items.0.can_remove', false);
        ContestBot::notices();
        ContestBot::notices();
        Http::assertSentCount(4);
        Http::assertSent(fn ($req) => str_contains($req['text'] ?? '', 'برنده جایزه نفر اول'));
        Http::assertSent(fn ($req) => str_contains($req['text'] ?? '', 'به حد نصاب لازم برای رتبه‌بندی نرسید'));
        Http::assertSent(fn ($req) => ($req['reply_markup']['inline_keyboard'][0][0]['url'] ?? '') === 'https://t.me/support_test');
        $delivery = ['action'=>'deliver','revision'=>3,'place'=>1];
        $this->postJson($url, $delivery)->assertOk();
        $this->postJson($url, $delivery)->assertOk();
        $this->assertSame(1, DB::table('growth_contest_prizes')->whereNotNull('delivered_at')->count());
        ContestBot::notices();
        ContestBot::notices();
        Http::assertSentCount(5);
        Http::assertSent(fn($r)=>$r['chat_id']==102 && str_contains($r['text'],'تحویل جایزه') && !isset($r['reply_markup']));
        $this->postJson($url,['place'=>2]+$delivery)->assertOk();
        $this->deleteJson('/api/growth/'.$id,['revision'=>3])->assertOk();
        $next=$this->contest();
        $this->patchJson('/api/growth/'.$next,['active'=>true,'revision'=>1,'version'=>1])->assertOk();
        $hook='/api/user-bot/webhook/partner/1/demo';
        $this->postJson($hook,['callback_query'=>['id'=>'final','data'=>"contest:results:$id",
            'from'=>['id'=>101],'message'=>['chat'=>['type'=>'private','id'=>101]]]])->assertOk();
        Http::assertSent(fn($r)=>str_contains($r['text']??'','عملکرد شما') && str_contains($r['text'],'رتبه نهایی: ۲')
            && str_contains($r['text'],'تحویل شده') && !isset($r['reply_markup']));
        $this->assertSame(50000, DB::table('panel_users')->value('credit'));
    }

    public function test_contest_close_rechecks_refunds_pauses_and_late_sales(): void
    {
        $id = $this->contest();
        $this->patchJson('/api/growth/'.$id, ['version'=>1,'active'=>true,'revision'=>1])->assertOk();
        $campaign = FriendContest::live($this->b);
        $now = time();
        $rules = Campaigns::rules($campaign);
        $rules['periods'] = [[$now-3600, $now-1800], [$now-900, null]];
        DB::table('growth_campaigns')->where('id', $id)->update(['starts'=>$now-3600, 'rules'=>json_encode($rules)]);
        foreach ([2000, 1000, 20, 100] as $i=>$age) {
            $chat = 950 + $i;
            $session = UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>$chat,'telegram_chat_id'=>$chat]);
            FriendContest::enter($this->b, $session, FriendContest::token($campaign, 101), null);
            DB::table('growth_contest_entries')->where('recipient',$chat)->update(['created_at'=>now()->subMinutes(55)]);
            $at = date('Y-m-d H:i:s', $now-$age);
            $sale = DB::table('user_bot_orders')->insertGetId([
                'session_id'=>$session->id,'approved_at'=>$at,'payment_confirmed_at'=>$at,
            ] + $this->purchase);
            FriendContest::purchased(1, $session->id);
            if ($i === 0) {
                DB::table('user_bot_orders')->where('id',$sale)->update(['payload'=>'{"refunded":true}']);
            }
        }
        $url = '/api/growth/'.$id.'/results';
        $old = $this->getJson($url)->assertOk()->assertJsonPath('verified', 3)->json('digest');
        DB::table('growth_campaigns')->where('id',$id)->update(['ends'=>$now-60]);
        $this->postJson($url, ['action'=>'finalize','revision'=>2,'digest'=>$old])->assertStatus(409);
        $final = $this->getJson($url)->assertOk()->assertJsonPath('verified', 1)->assertJsonCount(0, 'leaders');
        $this->postJson($url, ['action'=>'finalize','revision'=>2,'digest'=>$final->json('digest')])->assertOk();
        $this->assertDatabaseCount('growth_contest_prizes', 0);
    }

    public function test_contest_isolation_overlap_and_admin_totals(): void
    {
        $id = $this->contest();
        $activate = ['version'=>1, 'active'=>true, 'revision'=>1];
        $this->patchJson('/api/growth/'.$id, $activate)->assertOk();
        $overlap = $this->contest();
        $this->patchJson('/api/growth/'.$overlap, $activate)->assertStatus(422);
        $campaign = FriendContest::live($this->b);
        $token = FriendContest::token($campaign, 101);
        FriendContest::enter($this->b, $this->s, $token, null);
        $session = UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>850,'telegram_chat_id'=>850]);
        FriendContest::enter($this->b, $session, $token.'0', null);
        FriendContest::enter($this->b, $session, FriendContest::token($campaign, 850), null);
        $this->assertDatabaseCount('growth_contest_entries', 0);
        FriendContest::enter($this->b, $session, $token, null);
        FriendContest::enter($this->b, $session, FriendContest::token($campaign, 102), null);
        $this->assertDatabaseCount('growth_contest_entries', 1);
        $this->assertDatabaseHas('growth_contest_entries', ['sender'=>101]);
        $url = '/api/growth/'.$id.'/results';
        DB::table('panel_users')->insert(['id'=>4, 'role'=>2,'code'=>'four','email'=>'four@example.test','banned'=>0]);
        foreach ([4=>'partner',9=>'admin'] as $owner=>$role) {
            DB::table('user_bot_settings')->insert(['id'=>$owner, 'owner_id'=>$owner, 'owner_type'=>$role,
                'bot_token'=>'test','activation_state'=>'activated','is_enabled'=>1,'bot_username'=>'demobot','active_users_only'=>0]);
        }
        Sanctum::actingAs(User::findOrFail(4));
        $this->getJson($url)->assertNotFound();
        Sanctum::actingAs(User::findOrFail(9));
        $today = now('Asia/Tehran')->format('Y-m-d');
        $this->getJson("/api/admin/growth/report?from=$today&to=$today&scope=partners")
            ->assertOk()->assertJsonPath('stats.contest_entries', 1)->assertJsonPath('stats.campaigns', 2);
        $this->getJson("/api/admin/growth/report?from=$today&to=$today&scope=direct")
            ->assertOk()->assertJsonPath('stats.contest_entries', 0);
        $this->getJson($url)->assertOk()->assertJsonPath('invites', 1);
        $this->postJson($url, ['action'=>'finalize','revision'=>2,'digest'=>str_repeat('a',64)])->assertStatus(422);
    }

    public function test_retired_sponsorship_cannot_affect_new_prices_or_override_historical_amounts(): void
    {
        $old = ['special'=>true,'special_rate'=>50,'special_start'=>time()-60,'special_end'=>time()+60];
        DB::table('growth_settings')->update(['costs'=>json_encode($old + Campaigns::costs())]);
        $this->assertArrayNotHasKey('special_rate', Campaigns::costs());
        app(Gifts::class)->issue($this->b, $this->s, 1, 1, 'new-gift');
        $gift = DB::table('growth_gifts')->first();
        $this->assertNull($gift->promotion);
        $this->assertSame(100, json_decode($gift->snapshot, true)['percent']);
        $this->assertSame([500,500], Campaigns::charges(['tariff'=>['trial'=>1000], 'percent'=>50], 'trial'));
        $this->assertSame([1000,0], Campaigns::charges(['tariff'=>['trial'=>1000], 'percent'=>100], 'trial'));
        Sanctum::actingAs(User::findOrFail(1));
        $rates = $this->getJson('/api/growth')->assertOk()->json('rates');
        $this->assertSame(['minimum'=>30,'link_hours'=>72], $rates);
    }

    public function test_contest_notice_failure_does_not_repeat_and_migration_round_trips(): void
    {
        $id = $this->contest();
        DB::table('growth_contest_prizes')->insert(['campaign_id'=>$id,'sender'=>101,'score'=>10,'place'=>1,'amount'=>500000]);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*'=>Http::response(['ok'=>false], 403)]);
        ContestBot::notices();
        ContestBot::notices();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('growth_contest_prizes', ['sender'=>101,'notice'=>'unconfirmed','delivered_at'=>null]);
        $migration = require database_path('migrations/2026_12_18_000002_friend_contests.php');
        $migration->down();
        $this->assertNull(FriendContest::live($this->b));
        $migration->up();
        $this->assertDatabaseCount('growth_contest_entries', 0);
        $this->assertDatabaseCount('growth_contest_prizes', 0);
        $this->assertDatabaseHas('growth_campaigns', ['id'=>1, 'title'=>'Test']);
    }

    public function test_reports_scope_by_bot_kind_and_tehran_event_date(): void
    {
        $id = $this->contest();
        $day = '2026-12-16';
        $start = \Carbon\Carbon::parse($day, 'Asia/Tehran')->startOfDay()->setTimezone(config('app.timezone'));
        $before = $start->copy()->subSecond();
        $after = $start->copy()->addDay();
        $campaign = DB::table('growth_campaigns')->where('id', $id);
        $rules = Campaigns::rules($campaign->first());
        $rules['finalized_at'] = $start->timestamp;
        $campaign->update(['rules'=>json_encode($rules), 'created_at'=>$before]);
        DB::table('growth_campaigns')->where('id', 1)->update(['created_at'=>$start]);
        app(Gifts::class)->issue($this->b, $this->s, 1, 1, 'gift-report');
        DB::table('growth_gifts')->update(['created_at'=>$start, 'partner_spent'=>2500, 'sponsor_spent'=>500]);
        foreach ([101=>[$before, $start], 102=>[$before, $before, $start], 103=>[$start, $after, null]] as $sender=>$dates) {
            foreach ($dates as $i=>$date) {
                DB::table('growth_contest_entries')->insert([
                    'campaign_id'=>$id,'setting_id'=>1,'owner_id'=>1,'sender'=>$sender,'session_id'=>$sender*10+$i,
                    'recipient'=>$sender*10+$i,'created_at'=>$before,'verified_at'=>$date,
                ]);
            }
        }
        foreach ([101,102] as $i=>$sender) {
            DB::table('growth_contest_prizes')->insert([
                'campaign_id'=>$id,'sender'=>$sender,'place'=>$i+1,'score'=>2,
                'amount'=>500000-$i*200000,'delivered_at'=>$i ? null : $start,
            ]);
        }
        $query = "?from=$day&to=$day";
        $own = '/api/growth/report'.$query;
        $all = '/api/admin/growth/report'.$query;
        $this->getJson($own.'&kind=all&scope=mine')->assertOk()
            ->assertJsonPath('stats.campaigns', 2)->assertJsonPath('stats.total_cost', 2500)
            ->assertJsonMissingPath('stats.sponsor_spent')->assertJsonPath('stats.verified', 3)
            ->assertJsonPath('stats.qualified', 1)->assertJsonPath('stats.winners', 2)
            ->assertJsonPath('stats.outstanding', 1)->assertJsonPath('stats.delivered', 1)
            ->assertJsonPath('stats.delivered_amount', 500000);
        $this->getJson($own.'&kind=contest')->assertOk()->assertJsonMissingPath('stats.invites')
            ->assertJsonMissingPath('stats.total_cost')->assertJsonPath('stats.campaigns', 1);
        $this->getJson($own.'&kind=friends')->assertOk()->assertJsonPath('stats.invites', 1)
            ->assertJsonPath('stats.campaigns', 1)->assertJsonMissingPath('stats.winners');
        $this->getJson($own.'&scope=direct')->assertStatus(422);
        $this->getJson($own.'&kind=invalid')->assertStatus(422);
        $this->getJson($all)->assertForbidden();
        $this->getJson('/api/growth/report?kind=contest&from=2026-12-17&to=2026-12-17')
            ->assertOk()->assertJsonPath('stats.verified', 1)->assertJsonPath('stats.qualified', 1)
            ->assertJsonPath('stats.delivered_amount', 0)->assertJsonPath('stats.winners', 0);
        DB::table('panel_users')->insert(['id'=>5, 'role'=>2, 'code'=>'five','email'=>'five@example.test','banned'=>0]);
        foreach ([5=>'partner',9=>'admin'] as $owner=>$role) {
            DB::table('user_bot_settings')->insert(['id'=>$owner,'owner_id'=>$owner,'owner_type'=>$role,
                'bot_token'=>'test','activation_state'=>'activated','is_enabled'=>1,'bot_username'=>'demobot','active_users_only'=>0]);
        }
        Sanctum::actingAs(User::findOrFail(5));
        $this->getJson($own.'&owner_id=1&setting_id=1')->assertOk()->assertJsonPath('stats.campaigns',0)
            ->assertJsonPath('stats.delivered_amount',0)->assertJsonPath('stats.total_cost',0)
            ->assertJsonPath('stats.verified',0)->assertJsonPath('stats.winners',0);
        Sanctum::actingAs(User::findOrFail(9));
        $this->getJson($all.'&scope=partners&kind=all')->assertOk()
            ->assertJsonPath('stats.campaigns',2)->assertJsonPath('stats.total_cost',3000)
            ->assertJsonPath('stats.delivered_amount',500000);
        $this->getJson($all.'&scope=direct')->assertOk()->assertJsonPath('stats.campaigns',0)
            ->assertJsonPath('stats.winners',0)->assertJsonPath('stats.verified',0);
    }

    public function test_leader_names_use_only_private_sessions_of_the_organizer_and_do_not_change_the_digest(): void
    {
        $id = $this->contest('join');
        $url = '/api/growth/'.$id.'/results';
        DB::table('growth_campaigns')->where('id',$id)->update(['ends'=>time()-1]);
        foreach ([101,101,101,102,102] as $i=>$sender) {
            DB::table('growth_contest_entries')->insert([
                'campaign_id'=>$id,'setting_id'=>1,'owner_id'=>1,'sender'=>$sender,
                'session_id'=>900+$i,'recipient'=>900+$i,'created_at'=>now(),'verified_at'=>now(),
            ]);
        }
        DB::table('user_bot_sessions')->where('id',1)->update(['telegram_username'=>'example_user']);
        DB::table('user_bot_sessions')->insert(['setting_id'=>9,'telegram_user_id'=>'102','telegram_chat_id'=>'102','telegram_username'=>'unrelated']);
        $response = $this->getJson($url)->assertOk()->assertJsonPath('leaders.0.username','example_user')
            ->assertJsonPath('leaders.1.username',null)->assertJsonPath('leaders.1.sender',102);
        DB::table('user_bot_sessions')->where('id',1)->update(['telegram_username'=>'renamed_user']);
        $this->postJson($url, ['action'=>'finalize','revision'=>1,'digest'=>$response->json('digest')])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('leaders.0.username','renamed_user');
        DB::table('user_bot_sessions')->where('id',1)->update(['telegram_username'=>'bad/user']);
        $this->getJson($url)->assertOk()->assertJsonPath('leaders.0.username',null)->assertJsonPath('leaders.0.sender',101);
        DB::table('user_bot_settings')->insert(['id'=>9,'owner_id'=>9,'owner_type'=>'admin',
            'bot_token'=>'test','activation_state'=>'activated','is_enabled'=>1,'bot_username'=>'demobot','active_users_only'=>0]);
        Sanctum::actingAs(User::findOrFail(9));
        $this->getJson($url)->assertOk()->assertJsonMissingPath('leaders.0.sender')
            ->assertJsonMissingPath('leaders.0.username')->assertJsonPath('leaders.0.score',3);
    }

    public function test_contest_keyboard_guest_access_terms_and_old_result_scope(): void
    {
        $id=$this->contest();
        $this->patchJson('/api/growth/'.$id,['active'=>true,'revision'=>1,'version'=>1])->assertOk();
        $api=new \App\Services\UserBot\UserBotTelegram('test');
        $guest=UserBotSession::find(2);
        $this->assertSame([],ContestBot::rows($this->b,$guest));
        ContestBot::show($api,$this->b,$guest);
        Http::assertSent(fn($r)=>($r['reply_markup']['keyboard'][0][0]??'')==='🔐 ورود' && !str_contains($r['text'],'fc_'));
        $this->assertSame([[ContestBot::MENU]],ContestBot::rows($this->b,$this->s));
        ContestBot::show($api,$this->b,$this->s);
        Http::assertSent(fn($r)=>($r['reply_markup']['inline_keyboard'][1][0]['callback_data']??'')==="contest:terms:$id"
            && !str_contains($r['reply_markup']['inline_keyboard'][0][0]['url'],'&text='));
        $this->postJson('/api/user-bot/webhook/partner/1/demo',['callback_query'=>['id'=>'terms','data'=>"contest:terms:$id",
            'from'=>['id'=>101],'message'=>['chat'=>['type'=>'private','id'=>101]]]])->assertOk();
        Http::assertSent(fn($r)=>str_contains($r['text']??'','در صورت برابری') && !str_contains($r['text'],'ترافیک')
            && ($r['reply_markup']['inline_keyboard'][0][0]['callback_data']??'')==="contest:menu:$id");
    }

    public function test_contest_progress_pause_end_and_no_winners(): void
    {
        $id=$this->contest();
        $this->patchJson('/api/growth/'.$id,['active'=>true,'revision'=>1,'version'=>1])->assertOk();
        $c=FriendContest::live($this->b);
        $guest=UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>700,'telegram_chat_id'=>700]);
        FriendContest::enter($this->b,$guest,FriendContest::token($c,101),null);
        $this->patchJson('/api/growth/'.$id,['active'=>false,'revision'=>2,'version'=>1])->assertOk();
        $this->deleteJson('/api/growth/'.$id,['revision'=>3])->assertStatus(422);
        $this->assertSame([[ContestBot::MENU]],ContestBot::rows($this->b,$this->s));
        $this->assertSame([],ContestBot::rows($this->b,$guest->forceFill(['is_logged_in'=>true])));
        $api=new \App\Services\UserBot\UserBotTelegram('test');
        ContestBot::show($api,$this->b,$this->s);
        Http::assertSent(fn($r)=>str_contains($r['text'],'متوقف شده') && !str_contains($r['text'],'fc_'));
        DB::table('growth_campaigns')->where('id',$id)->update(['ends'=>time()-1]);
        DB::table('growth_contest_participants')->update(['end_due'=>time()-1]);
        ContestBot::notices();
        ContestBot::notices();
        Http::assertSentCount(2);
        Http::assertSent(fn($r)=>str_contains($r['text'],'مسابقه به پایان رسید') && !isset($r['reply_markup']));
        ContestBot::show($api,$this->b,$this->s);
        Http::assertSent(fn($r)=>str_contains($r['text'],'در انتظار تأیید نتایج'));
        $url='/api/growth/'.$id.'/results';
        $digest=$this->getJson($url)->assertOk()->json('digest');
        $this->postJson($url,['action'=>'finalize','revision'=>3,'digest'=>$digest])->assertOk();
        ContestBot::notices();
        ContestBot::notices();
        Http::assertSentCount(4);
        Http::assertSent(fn($r)=>str_contains($r['text'],'بدون برنده') && !isset($r['reply_markup']));
        $this->assertSame([],ContestBot::rows($this->b,$this->s));
    }

    public function test_progress_batch_threshold_and_duplicate_protection(): void
    {
        $id=$this->contest('join');
        $c=DB::table('growth_campaigns')->find($id);
        $r=Campaigns::rules($c);
        $r['channel']='@demo';
        DB::table('growth_campaigns')->where('id',$id)->update(['active'=>1,'rules'=>json_encode($r)]);
        $bot=$this->b->forceFill(['force_channel_join_enabled'=>true,'force_channel_join_chat'=>'@demo']);
        $c=FriendContest::live($bot);
        foreach ([1,1,3] as $batch=>$n) {
            for ($i=0;$i<$n;$i++) {
                $chat=500+10*$batch+$i;
                $guest=UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>$chat,'telegram_chat_id'=>$chat]);
                FriendContest::enter($bot,$guest,FriendContest::token($c,101),false);
                FriendContest::joined($bot,$guest);
                FriendContest::joined($bot,$guest);
            }
            ContestBot::notices();
            Http::assertSentCount($batch);
            $this->assertDatabaseHas('growth_contest_participants',['campaign_id'=>$id,'sender'=>101,'pending'=>$n]);
            DB::table('growth_contest_participants')->update(['progress_due'=>time()-1]);
            ContestBot::notices();
            ContestBot::notices();
            Http::assertSentCount($batch+1);
        }
        Http::assertSent(fn($r)=>str_contains($r['text'],'یک دعوت موفق')&&!str_contains($r['text'],'رتبه فعلی'));
        Http::assertSent(fn($r)=>str_contains($r['text'],'تبریک')&&str_contains($r['text'],'رتبه فعلی'));
        Http::assertSent(fn($r)=>str_contains($r['text'],'۳ دعوت موفق')&&str_contains($r['text'],'<b>۵</b>'));
        Http::assertNotSent(fn($r)=>isset($r['reply_markup']));
        foreach ([['active_users_only'=>true],['force_channel_join_enabled'=>false],['force_channel_join_chat'=>'@another']] as $change) {
            try {
                FriendContest::guardSettings($bot,$change);
                $this->fail('Expected locked setting');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(422,$e->getStatusCode());
            }
        }
        FriendContest::guardSettings($bot,['force_channel_join_chat'=>'@DEMO']);
    }

    public function test_result_snapshot_pagination_privacy_and_delivery_before_dispatch(): void
    {
        $id=$this->contest('join');
        DB::table('growth_campaigns')->where('id',$id)->update(['ends'=>time()-1]);
        $items=[];
        foreach (range(101,505) as $sender) {
            foreach (range(1,$sender===505?3:2) as $i) {
                $items[]=['campaign_id'=>$id,'setting_id'=>1,'owner_id'=>1,'sender'=>$sender,'recipient'=>$sender*10+$i,
                    'session_id'=>$sender*10+$i,'created_at'=>now(),'verified_at'=>now()->startOfDay()];
            }
        }
        foreach(array_chunk($items,100) as $chunk) DB::table('growth_contest_entries')->insert($chunk);
        $url='/api/growth/'.$id.'/results';
        $digest=$this->getJson($url)->assertOk()->json('digest');
        $this->postJson($url,['action'=>'finalize','revision'=>1,'digest'=>$digest])->assertOk();
        $this->assertDatabaseHas('growth_contest_participants',['sender'=>504,'position'=>405]);
        $this->assertDatabaseHas('growth_contest_participants',['sender'=>505,'position'=>1]);
        $this->postJson($url,['action'=>'deliver','place'=>2,'revision'=>2])->assertOk();
        ContestBot::notices();
        Http::assertSent(fn($r)=>$r['chat_id']==101 && str_contains($r['text'],'تحویل جایزه') && count($r['reply_markup']['inline_keyboard'])===1);
        $this->assertDatabaseHas('growth_contest_participants',['sender'=>101,'delivery_due'=>null]);
        $this->assertDatabaseMissing('growth_contest_participants',['sender'=>101,'last_notice'=>'delivery:sent']);
        $c=DB::table('growth_campaigns')->find($id);
        $this->assertNull(\App\Services\Growth\ContestNotices::results($c,9999));
        $this->assertStringContainsString('تحویل شده',\App\Services\Growth\ContestNotices::results($c,101));
        $this->assertStringNotContainsString('تحویل شده',\App\Services\Growth\ContestNotices::results($c,102));
    }

    public function test_channel_outage_retry_and_owner_alert_throttling(): void
    {
        $this->contest('join');
        DB::table('user_bot_settings')->update(['force_channel_join_enabled'=>1,'force_channel_join_chat'=>'@demo','owner_telegram_chat_id'=>777]);
        $hook='/api/user-bot/webhook/partner/1/demo';
        foreach ([600,601] as $chat) {
            $this->postJson($hook,['message'=>['from'=>['id'=>$chat],'chat'=>['id'=>$chat,'type'=>'private'],'text'=>'/start']])->assertOk();
        }
        Http::assertSent(fn($r)=>($r['reply_markup']['inline_keyboard'][0][0]['callback_data']??'')==='channel_retry');
        $this->assertCount(1,Http::recorded(fn($r)=>($r['chat_id']??null)==777));
        Http::assertNotSent(fn($r)=>str_contains($r['text']??'','هنوز عضو'));
    }


    public function test_existing_entrants_migrate_without_duplicate_notices_and_shared_accounts_are_limited(): void
    {
        $id=$this->contest();
        $this->patchJson('/api/growth/'.$id,['active'=>true,'revision'=>1,'version'=>1])->assertOk();
        $c=FriendContest::live($this->b);
        DB::table('user_bot_accounts')->insert(['session_id'=>2,'user_id'=>1,'account_sub_link'=>'https://example.test/s/'.str_repeat('a',32)]);
        DB::table('user_bot_sessions')->where('id',2)->update(['is_logged_in'=>1]);
        foreach ([101,102,103] as $sender) {
            $chat=500+$sender;
            $guest=UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>$chat,'telegram_chat_id'=>$chat]);
            FriendContest::enter($this->b,$guest,FriendContest::token($c,$sender),null);
        }
        $this->assertDatabaseCount('growth_contest_entries',1);
        $this->assertDatabaseHas('growth_contest_participants',['sender'=>101,'account_id'=>1]);
        ContestBot::show(new \App\Services\UserBot\UserBotTelegram('test'),$this->b,UserBotSession::find(2));
        Http::assertSent(fn($r)=>str_contains($r['text'],'قبلاً در این مسابقه')&&!str_contains($r['text'],'fc_'));
        $migration=require database_path('migrations/2026_12_18_000003_contest_participants.php');
        $migration->down();
        $migration->up();
        $this->assertDatabaseHas('growth_contest_participants',['sender'=>101,'end_due'=>$c->ends,'progress_due'=>null]);
        ContestBot::notices();
        Http::assertSentCount(1);
    }

    public function test_issued_contest_link_survives_logout_without_premature_enrollment(): void
    {
        $id = $this->contest();
        $this->patchJson('/api/growth/'.$id, ['active'=>true,'revision'=>1,'version'=>1])->assertOk();
        $bot = $this->b->fresh();
        $campaign = FriendContest::live($bot);
        $token = FriendContest::token($campaign,101);
        $api = new \App\Services\UserBot\UserBotTelegram('test');
        ContestBot::show($api,$bot,$this->s);
        ContestBot::show($api,$bot,$this->s);
        Http::assertSent(fn($req)=>str_contains($req['text']??'', $token));
        $this->assertDatabaseCount('growth_contest_links',1);
        $this->assertDatabaseHas('growth_contest_links',['campaign_id'=>$id,'sender'=>101,'account_id'=>1]);
        $this->assertDatabaseCount('growth_contest_participants',0);
        $this->assertDatabaseCount('growth_contest_entries',0);
        DB::table('user_bot_sessions')->where('id',1)->update(['is_logged_in'=>0]);
        DB::table('user_bot_accounts')->where('session_id',1)->delete();
        foreach ([802,803] as $chat) {
            $guest=UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>$chat,'telegram_chat_id'=>$chat]);
            FriendContest::enter($bot,$guest,$token,null);
        }
        $this->assertDatabaseCount('growth_contest_links',0);
        $this->assertDatabaseCount('growth_contest_participants',1);
        $this->assertDatabaseHas('growth_contest_participants',['sender'=>101,'account_id'=>1]);
        $this->assertDatabaseCount('growth_contest_entries',2);
        DB::table('growth_campaigns')->where('id',$id)->update(['active'=>0]);
        $guest=UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>804,'telegram_chat_id'=>804]);
        FriendContest::enter($bot,$guest,$token,null);
        $this->assertDatabaseCount('growth_contest_entries',2);
    }

    public function test_gift_eligibility_and_first_purchase_are_local_to_the_issuing_bot(): void
    {
        $gifts=app(Gifts::class);
        $recipient=UserBotSession::find(2);
        $token=substr($gifts->issue($this->b,$this->s,1,1,'scope-a'),-40);
        $other=substr($gifts->issue($this->b,$this->s,1,1,'scope-b'),-40);
        DB::table('panel_users')->insert(['id'=>4,'role'=>2,'code'=>'other','email'=>'other@other.test','credit'=>80000,'banned'=>0]);
        DB::table('user_bot_settings')->insert(['id'=>4,'owner_id'=>4,'owner_type'=>'partner','owner_telegram_chat_id'=>102,'bot_token'=>'other','is_enabled'=>1,'active_users_only'=>0]);
        DB::table('user_bot_sessions')->insert(['id'=>40,'setting_id'=>4,'telegram_user_id'=>102,'telegram_chat_id'=>102,'is_logged_in'=>1]);
        DB::table('user_bot_accounts')->insert(['session_id'=>40,'user_id'=>25,'account_sub_link'=>'other']);
        $foreign=DB::table('user_bot_orders')->insertGetId(['setting_id'=>4,'session_id'=>40,'target_user_id'=>25]+$this->purchase);
        Tools::record('trial',Gifts::key($recipient),4,'used',[],['setting'=>4,'member'=>40]);
        $migration=require database_path('migrations/2026_12_18_000004_scope_gifts_and_contest_links.php');
        $migration->down();
        DB::table('growth_gifts')->where('secret_hash',hash('sha256',$other))->update([
            'setting_id'=>4,'owner_id'=>4,'recipient'=>40,'recipient_key'=>Gifts::key($recipient),'state'=>'expired',
        ]);
        $migration->up();
        $trial=$gifts->activate($this->b,$recipient,$token);
        $this->assertEquals($trial->id,$gifts->activate($this->b,$recipient,$token)->id);
        $this->assertSame(2,DB::table('growth_gifts')->where('recipient_key',Gifts::key($recipient))->count());
        try {
            $migration->down();
            $this->fail('Unsafe rollback should be rejected before changing indexes');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('per-bot history',$e->getMessage());
        }
        $this->assertEquals(80000,DB::table('panel_users')->find(4)->credit);
        $service=app(\App\Services\Growth\GiftSettlement::class);
        $service->purchased(1,2);
        $gift=$gifts->find($this->b,$token);
        $this->assertSame('trial',$gift->state);
        $this->assertNull($gift->order_id);
        DB::table('user_bot_orders')->insert(['setting_id'=>4,'session_id'=>40,'target_user_id'=>25]+$this->purchase);
        $service->purchased(1,2);
        $this->assertSame('trial',$gifts->find($this->b,$token)->state);
        $tx=DB::table('panel_transactions')->insertGetId(['panel_user_id'=>1,'status'=>'success','amount'=>90000]);
        $buyer=DB::table('v2_user')->insertGetId(['email'=>'buyer@speed.com','plan_id'=>1,'account_plan_key'=>'volume_gig',
            'account_tariff_group_id'=>1,'service_type'=>'v2ray','banned'=>0]);
        $sale=DB::table('user_bot_orders')->insertGetId(['session_id'=>2,'target_user_id'=>$buyer,'payload'=>json_encode(['transaction_id'=>$tx])]+$this->purchase);
        $service->purchased(1,2);
        $service->purchased(1,2);
        $result=$gifts->find($this->b,$token);
        $this->assertEquals($sale,$result->order_id);
        $this->assertSame('claimed',$result->state);
        $this->assertEquals(32*Campaigns::GB,DB::table('v2_user')->find(1)->transfer_enable);
        $this->assertEquals(80000,DB::table('panel_users')->find(4)->credit);
        $this->assertNotEquals($foreign,$sale);
        $third=substr($gifts->issue($this->b,$this->s,1,1,'scope-c'),-40);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('این هدیه ویژه کاربران جدید است.');
        $gifts->activate($this->b,$recipient,$third);
    }

    public function test_contest_issued_links_do_not_duplicate_a_shared_account(): void
    {
        $id=$this->contest();
        $this->patchJson('/api/growth/'.$id,['version'=>1,'active'=>true,'revision'=>1])->assertOk();
        $campaign=FriendContest::live($this->b);
        DB::table('user_bot_accounts')->insert(['session_id'=>2,'user_id'=>1,'account_sub_link'=>'https://example.test/s/'.str_repeat('a',32)]);
        DB::table('user_bot_sessions')->where('id',2)->update(['is_logged_in'=>1]);
        $api=new \App\Services\UserBot\UserBotTelegram('test');
        foreach ([1,2] as $session) ContestBot::show($api,$this->b,UserBotSession::find($session));
        $this->assertDatabaseCount('growth_contest_links',2);
        DB::table('user_bot_sessions')->update(['is_logged_in'=>0]);
        DB::table('user_bot_accounts')->delete();
        foreach ([101,102] as $sender) {
            $chat=$sender+700;
            $guest=UserBotSession::create(['setting_id'=>1,'telegram_user_id'=>$chat,'telegram_chat_id'=>$chat]);
            FriendContest::enter($this->b,$guest,FriendContest::token($campaign,$sender),null);
        }
        $this->assertDatabaseCount('growth_contest_entries',1);
        $this->assertDatabaseHas('growth_contest_entries',['sender'=>101,'recipient'=>801]);
        $this->assertDatabaseCount('growth_contest_participants',1);
    }

    public function test_reward_notices_show_only_actionable_buttons(): void
    {
        $gifts=app(Gifts::class);
        $token=substr($gifts->issue($this->b,$this->s,1,1,'buttons'),-40);
        $gift=$gifts->find($this->b,$token);
        $gift->state='ready';
        [, $rows]=\App\Services\Growth\GiftBot::notification($gift);
        $this->assertSame([['🎁 دریافت پاداش','pick:'.$gift->id]],$rows);
        $snapshot=json_decode($gift->snapshot,true);
        $snapshot['awaiting_account']=true;
        $gift->snapshot=json_encode($snapshot);
        [, $rows]=\App\Services\Growth\GiftBot::notification($gift);
        $this->assertSame([['📊 دعوت‌های من','history']],$rows);
        DB::table('growth_gifts')->where('id',$gift->id)->update(['state'=>'claimed','claimed_on'=>1]);
        $service=app(\App\Services\Growth\GiftSettlement::class);
        $gift=$gifts->find($this->b,$token);
        $service->notify($gift);
        $service->notify($gift);
        Http::assertSentCount(1);
        Http::assertSent(fn($r)=>str_contains($r['text']??'','پاداش معرفی دریافت کردید')&&!isset($r['reply_markup']));
    }

    public function test_retired_card_is_inaccessible_even_when_old_settings_are_enabled(): void
    {
        foreach ([0, 1] as $owner) {
            DB::table('growth_tools')->insert(['kind'=>'rescue', 'owner'=>$owner, 'enabled'=>1,
                'version'=>1, 'since'=>time(), 'rules'=>'{}']);
        }
        foreach ([1, 9] as $id) {
            Sanctum::actingAs(User::findOrFail($id));
            $this->assertNotContains('rescue', $this->getJson('/api/growth-tools')->assertOk()->json('kinds'));
            $this->getJson('/api/growth-tools/rescue')->assertNotFound();
            foreach (['save', 'opt', 'voucher'] as $action) {
                $this->postJson('/api/growth-tools/rescue', compact('action') + ['version'=>1])->assertNotFound();
            }
        }
        $this->assertNull(Tools::active('rescue',1));
        $this->assertDatabaseCount('panel_transactions',0);
    }

    public function test_emergency_access_is_absent_even_for_exhausted_accounts(): void
    {
        foreach ([0,1] as $owner) {
            DB::table('growth_tools')->insert(['kind'=>'emergency', 'owner'=>$owner, 'enabled'=>1,
                'version'=>1, 'since'=>time(), 'rules'=>'{}']);
        }
        foreach ([1,9] as $id) {
            Sanctum::actingAs(User::findOrFail($id));
            $this->assertNotContains('emergency',$this->getJson('/api/growth-tools')->assertOk()->json('kinds'));
            $this->getJson('/api/growth-tools/emergency')->assertNotFound();
            foreach (['save','opt'] as $action) {
                $this->postJson('/api/growth-tools/emergency',compact('action')+['version'=>1])->assertNotFound();
            }
        }
        DB::table('v2_user')->update(['u'=>30*Campaigns::GB]);
        DB::table('user_bot_orders')->insert($this->purchase);
        $accounts=new \App\Services\UserBot\BotAccounts($this->b,$this->s);
        foreach ([$accounts->home(),$accounts->guestHome(false)] as $keyboard) {
            $this->assertStringNotContainsString('اینترنت اضطراری',json_encode($keyboard,JSON_UNESCAPED_UNICODE));
        }
        DB::table('user_bot_settings')->update(['webhook_secret'=>'demo']);
        $message=['chat'=>['type'=>'private','id'=>101],'from'=>['id'=>101]];
        foreach (['tools:emergency','tools:receive:1','tools:renew'] as $action) {
            $this->postJson('/api/user-bot/webhook/partner/1/demo',['callback_query'=>[
                'from'=>['id'=>101],'id'=>'abc','data'=>$action,'message'=>$message]])->assertOk();
        }
        $this->assertNull(Tools::active('emergency',1));
        $this->assertDatabaseCount('growth_events',0);
        $this->assertDatabaseCount('panel_transactions',0);
        $this->assertDatabaseHas('v2_user',['id'=>1,'transfer_enable'=>30*Campaigns::GB]);
    }

    public function test_unknown_tool_buttons_do_not_reset_receipt_state(): void
    {
        DB::table('user_bot_settings')->update(['webhook_secret'=>'demo']);
        $hook='/api/user-bot/webhook/partner/1/demo';
        $message=['chat'=>['type'=>'private','id'=>102],'from'=>['id'=>102]];
        DB::table('user_bot_sessions')->where('id',2)->update(['state'=>'buy_waiting_receipt']);
        $this->postJson($hook,['callback_query'=>['from'=>['id'=>102],'id'=>'abc','data'=>'tools:card','message'=>$message]])->assertOk();
        $this->assertSame('buy_waiting_receipt',UserBotSession::find(2)->state);
        $this->assertDatabaseCount('user_bot_orders',1);
    }

    public function test_admin_zero_amount_grant_is_linked_only_on_delivery_and_visible_in_both_views(): void
    {
        Sanctum::actingAs(User::findOrFail(9));
        DB::table('panel_users')->where('id',9)->update(['credit'=>12345]);
        DB::table('growth_campaigns')->where('id',1)->update(['owner_id'=>9,'title'=>'معرفی به دوستان']);
        $id=DB::table('growth_gifts')->insertGetId(['owner_id'=>9,'setting_id'=>1,'campaign_id'=>1,'sender'=>1,
            'source_id'=>1,'sender_key'=>'test','secret_hash'=>'test','request_hash'=>'test','snapshot'=>'{}','state'=>'ready','expires'=>time()+600,'month'=>'1405-09','created_at'=>now(),'updated_at'=>now()]);
        $r=['service'=>'v2ray','reward'=>5];
        $class=\App\Services\Growth\Gifts::class;
        $class::wallet(9,$id,0,'gift_reward',$class::grantMeta($r));
        $history='/api/admin/users/transaction-records?email=a%40speed.com';
        $this->getJson($history)->assertOk()->assertJsonCount(0,'data');
        $class::delivered(DB::table('growth_gifts')->find($id),1,$r);
        $label='۵ گیگ پاداش «معرفی به دوستان»';
        $this->getJson($history)->assertOk()->assertJsonPath('data.0.campaign_label',$label)->assertJsonPath('data.0.amount',0);
        $this->getJson('/api/admin/transactions')->assertOk()->assertJsonPath('0.campaign_label',$label)
            ->assertJsonPath('0.balance_after',12345)->assertJsonPath('0.performed_by_role','telegram_bot');
        $this->assertDatabaseCount('panel_transactions',1);
        $this->assertSame('۳ روز پاداش «هدیه به دوستان»',$class::label('gift_reward',
            ['campaign_title'=>'هدیه به دوستان']+$class::grantMeta(['service'=>'smartdns','reward'=>3])));
    }

    public function test_standalone_league_is_retired()
    {
        Sanctum::actingAs(User::findOrFail(9));
        $this->getJson('/api/growth-tools/league')->assertNotFound();
        $this->postJson('/api/growth-tools/league',['action'=>'pay'])->assertNotFound();
    }

    public function test_sales_growth_uses_previous_period_floor_and_activated_sales_only()
    {
        $r = ['start' => now()->subDays(5)->format('Y-m-d H:i'), 'end' => now()->addDays(5)->format('Y-m-d H:i'), 'mode' => 'growth', 'partners' => [], 'min' => 100000, 'prizes' => [50000]];
        foreach ([[-8, 100000], [-2, 150000], [-1, 80000]] as [$age,$amount]) {
            $id = DB::table('panel_transactions')->insertGetId(['type' => 'account_extend', 'status' => 'success', 'direction' => 'debit', 'panel_user_id' => 1, 'amount' => $amount, 'created_at' => now()->addDays($age)]);
        }
        DB::table('speedbox_subscription_reservations')->insert(['transaction_id' => $id, 'state' => 'reserved']);
        $this->assertEquals(50,MonthlyLeague::ranking($r)[0]['score']);
        $this->assertSame([],MonthlyLeague::ranking(['min' => 100001] + $r));
    }
}
