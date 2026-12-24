<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\{TelegramWebhookController, UserBotWebhookController};
use App\Models\{PanelBotSession, PanelWalletCardTopup, User, UserBotAccount, UserBotOrder, UserBotPlan, UserBotSession, UserBotSetting};
use App\Services\UserBot\{BotAccounts as A, BotUsername as N, UserBotExpiryWarningRunner, UserBotKeyboard, UserBotOrderProcessor, UserBotTrafficWarningRunner};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Http, Schema};

final class UserBotAccountsTest extends ReservationTestCase
{
    private UserBotSetting $setting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['migration.repository']->createRepository();
        $files = [
            '2026_06_06_000001_create_user_bot_tables',
            '2026_06_06_161421_add_group_name_to_user_bot_plans_table',
            '2026_06_06_165044_add_order_code_to_user_bot_orders_table',
            '2026_06_22_120000_add_crypto_payment_to_user_bot_orders',
            '2026_06_22_130000_add_bsc_check_columns_to_user_bot_orders',
            '2026_07_26_000001_add_card_sms_auto_approve_fields',
            '2026_07_27_000002_create_user_bot_sms_tables',
            '2026_07_27_000003_add_card_processing_fields_to_user_bot_orders',
            '2026_10_05_000001_add_expiry_warning_tracking_to_user_bot_sessions_table',
            '2026_10_10_000004_add_user_bot_traffic_warning_tracking',
            '2026_12_12_000001_add_payment_confirmation_to_user_bot_orders',
            '2026_12_13_000001_create_user_bot_offers',
            '2026_12_20_000001_digital_store',
            '2026_12_20_000002_store_bot_orders',
            '2026_12_20_000003_flat_store_products',
            '2026_12_21_000001_store_support_delivery',
            '2026_12_21_000002_store_reseller_supply',
            '2026_12_22_000001_store_exchange_pricing',
            '2026_12_22_000002_store_sale_access',
        ];
        app('migrator')->run(array_map(fn ($file) => database_path("migrations/$file.php"), $files));
        Schema::table('panel_users', fn ($t) => $t->boolean('partner_code_locked')->default(false));
        foreach ([1 => 'one@rep.com', 2 => 'two@rep.com', 3 => 'replica@admin.com', 4 => 'rep@admin.com'] as $id => $email) {
            DB::table('v2_user')->insert(['id' => $id, 'email' => $email, 'password' => 'fixture', 'uuid' => fake()->uuid(),
                'token' => str_repeat((string) $id, 32), 'plan_id' => 10, 'group_id' => 1, 'transfer_enable' => 1000,
                'u' => 810, 'd' => 0, 'expired_at' => time() + 3600, 'account_group_type' => 'time',
                'account_tariff_group_id' => 1, 'account_plan_key' => '1m', 'account_plan_name' => 'Fixture',
                'created_at' => time(), 'updated_at' => time()]);
        }
        $this->setting = UserBotSetting::create(['owner_type' => 'partner', 'owner_id' => 1,
            'bot_token' => 'fixture', 'webhook_secret' => 'fixture', 'is_enabled' => true, 'active_users_only' => false]);
        UserBotPlan::create(['setting_id' => $this->setting->id, 'plan_key' => '1m', 'title' => 'یک ماه', 'price' => 1000]);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 123]])]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('giftPlans')]
    public function test_private_gift_join_delivery_and_paid_renewal(bool $volume): void
    {
        $this->migrateLinks();
        foreach (['2026_06_09_000010_add_force_channel_join_to_user_bot_settings_table',
            '2026_12_12_000001_add_public_username_to_user_bot_settings','2026_12_13_000002_track_user_bot_activation',
            '2026_12_16_000001_growth_gifts','2026_12_16_000005_bot_growth'] as $name) {
            (require database_path("migrations/$name.php"))->up();
        }
        Schema::table('panel_users', function ($t) {
            $t->boolean('banned')->default(false);
            $t->integer('referred_by_id')->nullable();
        });
        $this->setting->update(['bot_username'=>'FixtureBot','activation_state'=>'activated',
            'force_channel_join_enabled'=>true,'force_channel_join_chat'=>'@fixture','card_payment_enabled'=>true]);
        DB::table('panel_plan')->insert(['tariff_group_id'=>1,'v2_plan_id'=>20,'plan_key'=>'gig','enable'=>1,'default_price'=>'10']);
        if ($volume) {
            DB::table('panel_users')->where('id',1)->update(['partner_plan_type'=>'volume']);
            DB::table('panel_tariff_groups')->where('id',1)->update(['group_type'=>'volume']);
            DB::table('panel_plan')->where('plan_key','1m')->update(['plan_key'=>'volume_gig','default_price'=>'10']);
            DB::table('user_bot_plans')->update(['plan_key'=>'1_volume_gig','title'=>'حجمی']);
            DB::table('v2_user')->where('id',1)->update(['account_group_type'=>'volume','account_plan_key'=>'volume_gig']);
        }
        $sender=UserBotSession::create(['telegram_chat_id'=>'10','telegram_user_id'=>'10','setting_id'=>1]);
        (new A($this->setting,$sender))->save(1,$this->link(1));
        DB::table('user_bot_orders')->insert(['setting_id'=>1,'session_id'=>$sender->id,'target_user_id'=>1,'status'=>'done',
            'order_type'=>'buy_account','order_code'=>'paid1','amount'=>1000,'plan_key'=>$volume?'1_volume_gig':'1m',
            'payment_method'=>'card','payment_confirmed_at'=>now()]);
        $id=DB::table('growth_campaigns')->insertGetId(['setting_id'=>1,'owner_id'=>1,'title'=>'هدیه به دوستان','active'=>1,
            'starts'=>time()-60,'ends'=>time()+86400,'rules'=>json_encode(['kind'=>'friends','mb'=>512,'hours'=>24,'reward'=>2,'dns_reward'=>2])]);
        $link=app(\App\Services\Growth\Gifts::class)->issue($this->setting,$sender,$id,'v2ray','fixture');
        $token=explode('g_',$link)[1];
        $joined=false;
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        $qr=false;
        Http::fake(function ($request) use (&$joined,&$qr) {
            if (str_ends_with($request->url(),'/sendPhoto')) {
                $qr=str_contains($request->body(),'هدیه شما فعال شد') && str_contains($request->body(),'qrcode.png');
            }
            if (str_ends_with($request->url(),'/getChatMember')) return Http::response(['ok'=>true,'result'=>['status'=>$joined?'member':'left']]);
            return Http::response(['ok'=>true,'result'=>['message_id'=>123]]);
        });
        $callback=function ($data) {
            app(UserBotWebhookController::class)->handle(Request::create('/', 'POST', ['callback_query'=>[
                'id'=>'cb','from'=>['id'=>11],'data'=>$data,'message'=>['message_id'=>12,'chat'=>['id'=>11,'type'=>'private']]
            ]]),'partner',1,'fixture');
        };
        $friend=$this->send(11,'/start g_'.$token);
        $callback('userbot_check_join');
        self::assertSame(1,UserBotAccount::count());
        Http::assertSent(fn($r)=>str_contains($r['text']??'','هنوز عضو کانال نیستید'));
        $joined=true;
        $callback('userbot_check_join');
        Http::assertSent(fn($r)=>str_contains($r['text']??'','یک هدیه برای شما داریم'));
        $callback('gift:home');
        Http::assertSent(fn($r)=>($r['chat_id']??null)==11 && isset($r['reply_markup']['keyboard'])
            && str_contains($r['text']??'','خوش آمدید'));
        self::assertSame('issued',DB::table('growth_gifts')->value('state'));
        $callback('gift:use:'.$token);
        $callback('gift:use:'.$token);
        self::assertSame(2,UserBotAccount::count());
        self::assertSame(1,DB::table('panel_transactions')->where('type','gift_trial')->count());
        self::assertTrue($qr);
        $callback('gift:home');
        Http::assertSent(fn($r)=>($r['chat_id']??null)==11 && in_array(['🎁 هدیه به دوستان'],$r['reply_markup']['keyboard']??[],true));
        $this->send(10,'📊 دعوت‌های من');
        Http::assertSent(fn($r)=>($r['chat_id']??null)==10 && str_contains($r['text']??'','هدیه فعال شد')
            && ($r['reply_markup']['inline_keyboard'][0][0]['callback_data']??null)==='gift:home');
        $session=$this->send(11,A::RENEW);
        self::assertSame('renew_select_group',$session->state);
        $session=$this->send(11,'📁 '.array_key_first($session->state_data['group_options']));
        $button=$volume?'40':UserBotKeyboard::plans($session->state_data['plans'])['keyboard'][0][0];
        $session=$this->send(11,$button);
        self::assertSame('renew_account',$session->state_data['order_type']);
        self::assertSame('buy_select_payment_method',$session->state);
        Http::assertNotSent(fn($r)=>str_contains($r['text']??'','پاداش معرفی'));
        $before=$this->send(11,'💳 کارت به کارت');
        $callback('gift:home');
        self::assertSame('buy_waiting_receipt',$before->fresh()->state);
        self::assertSame($before->state_data,$before->fresh()->state_data);
        $this->send(11,'');
        $order=UserBotOrder::where('session_id',$friend->id)->firstOrFail();
        self::assertSame((int)DB::table('growth_gifts')->value('trial_id'),(int)$order->target_user_id);
        DB::table('v2_user')->where('id',$order->target_user_id)->update(['expired_at'=>time()-1]);
        $order->update(['payment_confirmed_at'=>now()]);
        $result=app(UserBotOrderProcessor::class)->approve($order);
        self::assertTrue($result['ok'],$result['message']??'');
        $job=app(\App\Services\Growth\GiftSettlement::class);
        $job->run();
        $job->run();
        self::assertSame('claimed',DB::table('growth_gifts')->value('state'));
        self::assertSame(1,DB::table('panel_transactions')->where('type','gift_reward')->count());
        self::assertSame(1,Http::recorded(fn($r)=>($r['chat_id']??null)==10 && str_contains($r['text']??'','پاداش معرفی دریافت کردید!'))->count());
        Http::assertNotSent(fn($r)=>($r['chat_id']??null)==11 && str_contains($r['text']??'','پاداش معرفی'));
    }

    public static function giftPlans(): array
    {
        return ['time'=>[false],'volume'=>[true]];
    }

    private function migrateLinks(): void
    {
        (require database_path('migrations/2026_12_15_000003_user_bot_accounts.php'))->up();
    }

    private function link(int $id): string
    {
        return 'https://example.test/s/'.str_repeat((string) $id, 32);
    }

    private function send(int $chat, string ...$messages): UserBotSession
    {
        foreach ($messages as $text) {
            $message = ['chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat], 'text' => $text];
            if ($text === '') $message['photo'] = [['file_id' => 'receipt', 'file_unique_id' => 'photo']];
            app(UserBotWebhookController::class)->handle(Request::create('/', 'POST', ['message' => $message]),
                $this->setting->owner_type, $this->setting->owner_id, 'fixture');
        }
        return UserBotSession::where('setting_id', $this->setting->id)->where('telegram_chat_id', $chat)->firstOrFail();
    }

    public function test_migration_preserves_login_and_markers_and_duplicate_login_is_idempotent(): void
    {
        $s = $this->send(10, '🔐 ورود', $this->link(1));
        $s->update(['traffic_warning_for' => str_repeat('a', 64)]);
        $this->migrateLinks();
        $this->migrateLinks();
        $this->send(10, A::MINE, A::ADD, $this->link(1));
        self::assertSame(1, UserBotAccount::count());
        self::assertSame($s->traffic_warning_for, UserBotAccount::first()->traffic_warning_for);
        DB::table('v2_user')->where('id', 1)->update(['token' => str_repeat('x', 32)]);
        self::assertFalse($this->send(10, '/start')->is_logged_in);
    }

    public function test_owner_scope_guest_continuation_and_independent_shared_account_rename(): void
    {
        $this->migrateLinks();
        foreach ([3, 4] as $other) {
            self::assertSame('waiting_login_link', $this->send(10, '/start', A::RENEW, $this->link($other))->state);
        }
        self::assertSame('renew_select_group', $this->send(10, $this->link(1))->state);
        $s = $this->send(10, '/start', A::MINE, A::ADD, $this->link(2), A::ALIAS, 'گوشی خودم', '/start', A::INFO);
        self::assertCount(2, $s->state_data['buttons']);
        self::assertArrayHasKey('🟡 گوشی خودم', $s->state_data['buttons']);
        $this->send(11, '🔐 ورود', $this->link(2), A::MINE, '🟡 two-rep', N::EDIT, 'New_name', N::CONFIRM);
        self::assertSame('new_name@rep.com', DB::table('v2_user')->find(2)->email);
        self::assertSame('گوشی خودم', UserBotAccount::where('session_id', $s->id)->where('user_id', 2)->value('alias'));
        self::assertFalse($this->send(11, A::MINE, '🟡 new_name-rep', A::REMOVE, N::CONFIRM)->is_logged_in);
        self::assertSame(2, UserBotAccount::where('session_id', $s->id)->count());
        self::assertSame(4, DB::table('v2_user')->count());
    }

    public function test_warning_fanout_does_not_switch_a_checkout_or_repeat_for_the_same_cycle(): void
    {
        $this->migrateLinks();
        $s = $this->send(10, '🔐 ورود', $this->link(1), A::MINE, A::ADD, $this->link(2), A::RENEW);
        $this->send(11, '🔐 ورود', $this->link(1));
        foreach ([UserBotExpiryWarningRunner::class, UserBotTrafficWarningRunner::class] as $runner) {
            self::assertSame(3, app($runner)->tick());
            self::assertSame(0, app($runner)->tick());
        }
        self::assertSame('two@rep.com', $s->fresh()->account_email);
        self::assertSame('renew_select_group', $s->fresh()->state);
        $this->send(11, A::MINE, A::ALL, N::CONFIRM);
        DB::table('v2_user')->increment('traffic_warning_version');
        self::assertSame(2, app(UserBotTrafficWarningRunner::class)->tick());
    }

    public function test_tariff_and_reset_rules_filter_home_and_single_target(): void
    {
        $this->migrateLinks();
        $s = $this->send(10, '🔐 ورود', $this->link(1), A::MINE, A::ADD, $this->link(2), '/start');
        $keyboard = fn () => array_merge(...UserBotKeyboard::forSession($s, $this->setting)['keyboard']);
        self::assertNotContains(A::TRAFFIC, $keyboard());
        DB::table('panel_plan')->insert(['tariff_group_id' => 1, 'v2_plan_id' => 10, 'plan_key' => 'gig', 'enable' => 1, 'default_price' => '100']);
        UserBotPlan::create(['setting_id' => $this->setting->id, 'plan_key' => '1_gig', 'title' => 'گیگ', 'price' => 100]);
        self::assertNotContains(A::TRAFFIC, $keyboard());
        DB::table('v2_plan')->where('id', 10)->update(['reset_traffic_method' => 1]);
        DB::table('v2_user')->where('id', 1)->update(['expired_at' => time() - 10]);
        self::assertContains(A::TRAFFIC, $keyboard());
        $s = $this->send(10, A::TRAFFIC);
        self::assertSame('traffic_waiting_gb', $s->state);
        self::assertSame('two@rep.com', $s->account_email);
    }

    public function test_optional_name_is_reserved_then_fulfilled_once_and_added_to_the_buyer(): void
    {
        $this->migrateLinks();
        $plan = ['plan_key' => '1m', 'title' => 'یک ماه', 'price' => 1000];
        $s = $this->send(10, '/start');
        $s->update(['state' => 'buy_select_plan', 'state_data' => ['plans' => [$plan]]]);
        $button = UserBotKeyboard::plans([$plan])['keyboard'][0][0];
        self::assertSame('buy_username', $this->send(10, $button, '-invalid', 'one', 'admin')->state);
        $this->send(10, N::AUTO, A::BACK, A::BACK, $button, 'Sina-12', '💳 کارت به کارت');
        $order = UserBotOrder::firstOrFail();
        self::assertSame('sina-12@rep.com', $order->requested_email);
        self::assertTrue(N::held($order->requested_email));
        $this->send(10, '');
        self::assertSame('pending', $order->fresh()->status);
        $processor = app(UserBotOrderProcessor::class);
        $result = $processor->approve($order);
        self::assertTrue($result['ok'], $result['message'] ?? '');
        $processor->approve($order);
        self::assertSame(1, UserBotAccount::count());
        self::assertSame('sina-12@rep.com', DB::table('v2_user')->find(UserBotAccount::first()->user_id)->email);
        self::assertTrue($s->fresh()->is_logged_in);
        self::assertFalse(N::held($order->requested_email));
    }

    public function test_first_purchase_discount_is_recorded_once_on_the_wallet_transaction(): void
    {
        $this->migrateLinks();
        $plan = ['plan_key' => '1m', 'title' => 'یک ماه', 'price' => 1000];
        $this->send(10, '/start')->update(['state' => 'buy_select_plan', 'state_data' => ['plans' => [$plan]]]);
        $this->send(10, UserBotKeyboard::plans([$plan])['keyboard'][0][0], 'buyer', '💳 کارت به کارت', '');
        $order = UserBotOrder::sole();
        $order->update(['amount' => 800, 'payload' => array_merge($order->payload, [
            'first_purchase' => ['percent' => 20, 'discount' => 200],
        ])]);
        $processor = app(UserBotOrderProcessor::class);
        self::assertTrue($processor->approve($order)['ok']);
        self::assertTrue($processor->approve($order)['ok']);
        $transaction = DB::table('panel_transactions')->sole();
        self::assertSame($transaction->id, $order->fresh()->payload['transaction_id']);
        self::assertSame(1000, (int) $transaction->amount);
        self::assertSame('تخفیف اولین خرید (۲۰٪)', json_decode($transaction->meta, true)['bot_discount_label']);
    }

    public function test_reserved_renewal_retains_the_festival_on_its_wallet_transaction(): void
    {
        $this->migrateLinks();
        $session = $this->send(10, '🔐 ورود', $this->link(1), A::RENEW);
        $plans = $session->state_data['plans'];
        $session->update(['state' => 'renew_select_plan', 'state_data' => ['plans' => $plans]]);
        $this->send(10, UserBotKeyboard::plans($plans)['keyboard'][0][0], '💳 کارت به کارت', '');
        $order = UserBotOrder::sole();
        $order->update(['amount' => 650, 'payload' => array_merge($order->payload, [
            'offer_title' => 'فروش ویژه', 'offer_percent' => 35,
        ])]);
        self::assertTrue(app(UserBotOrderProcessor::class)->approve($order)['ok']);
        $transaction = DB::table('panel_transactions')->sole();
        self::assertSame($transaction->id, DB::table('speedbox_subscription_reservations')->value('transaction_id'));
        self::assertSame('جشنوارهٔ فروش ویژه (۳۵٪)', json_decode($transaction->meta, true)['bot_discount_label']);
    }

    private function createPartnerSessions(): void
    {
        Schema::create('panel_bot_sessions', function (Blueprint $t) {
            $t->id();
            $t->integer('chat_id');
            $t->integer('panel_user_id');
            $t->string('state');
            $t->json('payload')->nullable();
            $t->string('temp_username')->nullable();
            $t->timestamp('last_activity')->nullable();
            $t->timestamps();
        });
    }

    public function test_wallet_card_instructions_survive_text_until_cancelled(): void
    {
        $this->createPartnerSessions();
        Schema::create('panel_wallet_receipts', function (Blueprint $t) {
            $t->id();
            $t->integer('card_topup_id');
            $t->string('status');
        });
        Schema::create('panel_wallet_card_topups', function (Blueprint $t) {
            $t->id();
            $t->integer('user_id');
            $t->integer('amount_irt');
            $t->integer('payable_amount_irt');
            $t->string('status');
            $t->string('card_number');
            $t->timestamp('expires_at');
            $t->json('meta')->nullable();
            $t->timestamps();
        });
        $s = PanelBotSession::create(['chat_id' => 41, 'panel_user_id' => 1, 'state' => 'logged_in']);
        $topup = PanelWalletCardTopup::create(['user_id' => 1, 'amount_irt' => 1000000, 'payable_amount_irt' => 1000342,
            'status' => 'pending', 'card_number' => '0000111122223333', 'expires_at' => now()->addMinutes(30)]);
        $bot = new class extends TelegramWebhookController {
            public array $deleted = [];
            public string $last = '';
            public function show(PanelBotSession $s, PanelWalletCardTopup $topup): void
            {
                $this->sendTelegramCardTopupMessage('41', $s, User::findOrFail(1), $topup);
            }
            public function input(string $text, ?array $document = null): void
            {
                $this->handleLoginMessage(['chat' => ['id' => 41], 'text' => $text, 'document' => $document]);
            }
            protected function downloadTelegramFileContent(string $fileId): ?string
            {
                return null;
            }
            protected function sendMsgKbResult(string $chatId, string $text, array $kb): array
            {
                $this->last = $text;
                return ['result' => ['message_id' => 42]];
            }
            protected function sendMsgKb(string $chatId, string $text, array $kb): void
            {
                $this->last = $text;
            }
            protected function deleteMsg(string $chatId, int $messageId): void
            {
                $this->deleted[] = [$chatId, $messageId];
            }
        };
        $bot->show($s, $topup);
        self::assertStringContainsString('<code>10003420</code> ریال', $bot->last);
        self::assertStringContainsString('زمان باقی‌مانده', $bot->last);
        self::assertStringNotContainsString('تومان', $bot->last);
        self::assertSame(1, substr_count($bot->last, 'تأیید آنی'));
        $bot->input('پرداخت کردم');
        self::assertStringContainsString('تصویر رسید', $bot->last);
        self::assertStringContainsString('مبلغ دقیق', $bot->last);
        $bot->input('', ['file_id' => 'other', 'mime_type' => 'text/plain']);
        self::assertStringContainsString('PDF', $bot->last);
        $bot->input('', ['file_id' => 'receipt', 'mime_type' => 'application/pdf']);
        self::assertStringContainsString('دریافت فایل رسید', $bot->last);
        self::assertSame([], $bot->deleted);
        self::assertSame(42, $s->fresh()->payload['payment_message_id']);
        $bot->input('لغو');
        self::assertSame([['41', 42]], $bot->deleted);
        self::assertSame('logged_in', $s->fresh()->state);
    }

    public function test_partner_lookup_rejects_substrings_and_confirmation_rechecks_ownership(): void
    {
        $this->migrateLinks();
        $this->createPartnerSessions();
        $bot = new class extends TelegramWebhookController {
            public array $last = [];
            public function input(string $text): void
            {
                $this->handleLoginMessage(['chat' => ['id' => 41, 'type' => 'private'], 'text' => $text]);
            }
            protected function sendMsgKb(string $chatId, string $text, array $kb): void
            {
                $this->last = [$text, $kb];
            }
        };
        $s = PanelBotSession::create(['chat_id' => 41, 'panel_user_id' => 1, 'state' => 'logged_in']);
        $bot->input(N::EDIT);
        $bot->input('replica-admin');
        self::assertSame('rename_lookup', $s->fresh()->state);
        $bot->input('one-rep');
        $bot->input('new-name');
        self::assertStringContainsString('new-name-rep', $bot->last[0]);
        self::assertArrayHasKey('keyboard', $bot->last[1]);
        DB::table('v2_user')->where('id', 1)->update(['email' => 'changed@admin.com']);
        $bot->input(N::CONFIRM);
        self::assertSame('changed@admin.com', DB::table('v2_user')->find(1)->email);
        $bot->input('two-rep');
        $bot->input('new-name');
        $bot->input(N::CONFIRM);
        self::assertSame('new-name@rep.com', DB::table('v2_user')->find(2)->email);
        self::assertSame('logged_in', $s->fresh()->state);
    }

    public function test_admin_bot_accepts_different_codes_and_uses_stable_paged_selections(): void
    {
        $this->migrateLinks();
        $this->setting->update(['owner_type' => 'admin', 'owner_id' => 2]);
        foreach (range(5, 7) as $id) {
            $fields = (array) DB::table('v2_user')->find(1);
            DB::table('v2_user')->insert(array_replace($fields, ['id' => $id, 'email' => "$id@rep.com",
                'token' => str_repeat((string) $id, 32), 'uuid' => fake()->uuid()]));
        }
        foreach (range(1, 7) as $id) $this->send(42, '/start', '🔐 ورود', $this->link($id));
        $s = $this->send(42, A::RENEW);
        self::assertCount(5, $s->state_data['buttons']);
        $s = $this->send(42, 'صفحه بعد ➡️');
        self::assertCount(2, $s->state_data['buttons']);
        $s = $this->send(42, '🟡 7-rep');
        self::assertSame('7@rep.com', $s->account_email);
        self::assertSame('renew_select_group', $s->state);
    }

    public function test_receipt_and_fulfilment_target_survive_selecting_another_account(): void
    {
        $this->migrateLinks();
        $s = $this->send(10, '🔐 ورود', $this->link(1), A::MINE, A::ADD, $this->link(2), A::RENEW);
        $s->update(['state' => 'renew_select_plan', 'state_data' => ['plans' => $s->state_data['plans']]]);
        $button = UserBotKeyboard::plans($s->state_data['plans'])['keyboard'][0][0];
        $this->send(10, $button, '💳 کارت به کارت', '');
        $order = UserBotOrder::firstOrFail();
        self::assertSame(2, $order->target_user_id);
        $s = $this->send(10, A::RENEW);
        self::assertSame('one@rep.com', $s->account_email);
        $caption = app(\App\Services\UserBot\UserBotOrderDeliveryService::class)->managerReceiptCaption($order, $s);
        self::assertStringContainsString('two-rep', $caption);
        self::assertStringNotContainsString('one-rep', $caption);
        $result = app(UserBotOrderProcessor::class)->approve($order);
        self::assertTrue($result['ok'], $result['message'] ?? '');
        self::assertSame(2, DB::table('speedbox_subscription_reservations')->value('user_id'));
    }

    public function test_second_buyer_cannot_hold_the_same_name_and_back_releases_it(): void
    {
        $this->migrateLinks();
        $plan = ['plan_key' => '1m', 'title' => 'یک ماه', 'price' => 1000];
        foreach ([10, 11] as $id) {
            $s = $this->send($id, '/start');
            $s->update(['state' => 'buy_select_plan', 'state_data' => ['plans' => [$plan]]]);
            $this->send($id, UserBotKeyboard::plans([$plan])['keyboard'][0][0], 'chosen');
        }
        $this->send(10, '💳 کارت به کارت');
        $this->send(11, '💳 کارت به کارت');
        self::assertSame(1, UserBotOrder::count());
        self::assertSame('buy_select_payment_method', $s->fresh()->state);
        $this->send(10, A::BACK);
        self::assertFalse(N::held('chosen@rep.com'));
        $this->send(11, '💳 کارت به کارت');
        self::assertSame($s->id, UserBotOrder::where('status', 'card_waiting_payment')->sole()->session_id);
    }

    public function test_first_info_request_resumes_after_login_and_unrelated_chats_are_ignored(): void
    {
        $this->migrateLinks();
        self::assertSame('waiting_login_link', $this->send(10, A::INFO)->state);
        $s = $this->send(10, $this->link(1));
        self::assertSame('one@rep.com', $s->account_email);
        self::assertNull($s->state);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendPhoto') || str_contains($r['text'] ?? '', 'one-rep'));
        $message = ['chat' => ['id' => -10, 'type' => 'group'], 'from' => ['id' => 10], 'text' => A::INFO];
        app(UserBotWebhookController::class)->handle(Request::create('/', 'POST', ['message' => $message]), 'partner', 1, 'fixture');
        self::assertSame(1, UserBotSession::count());
    }

    public function test_expired_hold_cannot_be_revived_and_automatic_volume_selection_preserves_amount(): void
    {
        $this->migrateLinks();
        $s = $this->send(10, '/start');
        $plan = ['plan_key' => '1m', 'title' => 'یک ماه', 'price' => 1000];
        $s->update(['state' => 'buy_select_plan', 'state_data' => ['plans' => [$plan]]]);
        $this->send(10, UserBotKeyboard::plans([$plan])['keyboard'][0][0], 'temp', '💳 کارت به کارت');
        $this->travel(31)->minutes();
        self::assertFalse(N::held('temp@rep.com'));
        $this->send(10, '');
        self::assertSame('expired', UserBotOrder::sole()->status);
        DB::table('panel_users')->where('id', 1)->update(['partner_plan_type' => 'both']);
        DB::table('panel_tariff_groups')->insert(['id' => 2, 'name' => 'volume', 'group_type' => 'volume',
            'enable' => 1, 'is_default' => 1, 'partner_access_mode' => 'all_partners']);
        DB::table('panel_plan')->insert(['tariff_group_id' => 2, 'v2_plan_id' => 10,
            'plan_key' => 'volume_gig', 'enable' => 1, 'default_price' => '2000']);
        $plan = ['plan_key' => '2_volume_gig', 'title' => 'حجمی', 'price' => 2000];
        UserBotPlan::create($plan + ['setting_id' => $this->setting->id]);
        $s->update(['state' => 'buy_waiting_volume_gb', 'state_data' => ['order_type' => 'buy_account', 'selected_plan' => $plan]]);
        self::assertSame('buy_username', $this->send(10, '25')->state);
        $s = $this->send(10, N::AUTO);
        self::assertSame(50000, $s->state_data['amount']);
        self::assertNull($s->state_data['requested_email']);
        self::assertSame('buy_select_payment_method', $s->state);
    }
}
