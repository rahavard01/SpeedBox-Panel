<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\UserBotWebhookController;
use App\Models\UserBotOrder;
use App\Services\UserBot\UserBotCardOrderApprovalService;
use App\Services\UserBot\UserBotFinancePeriods;
use App\Services\UserBot\UserBotFinanceReport;
use App\Services\UserBot\UserBotOrderProcessor;
use App\Services\UserBotCryptoOrderVerifier;
use App\Support\JalaliCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class UserBotFinanceReportTest extends TestCase
{
    private Application $app;
    private string $timezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tehran');
        $this->app = new Application();
        $this->app->instance('config', new Repository(['app' => ['timezone' => 'Asia/Tehran']]));
        $database = new Manager($this->app);
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $database->bootEloquent();
        $this->app->instance('db', $database->getDatabaseManager());
        $this->app->instance('db.schema', $database->getConnection()->getSchemaBuilder());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->schema();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        date_default_timezone_set($this->timezone);
        parent::tearDown();
    }

    public function test_reports_and_both_trends_use_confirmed_payments_and_original_prices(): void
    {
        $now = JalaliCalendar::date(1405, 9, 20)->setTime(15, 30);
        $this->order(['payment_confirmed_at' => $now->subMinute(), 'approved_at' => $now->addDay(),
            'status' => 'card_processing', 'amount' => 200000, 'card_sms_payable_amount' => 200013]);
        $this->order(['payment_confirmed_at' => $now->subHour(), 'order_type' => 'renew_account', 'amount' => 110000]);
        $this->order(['payment_confirmed_at' => $now->subDay(), 'order_type' => 'buy_traffic', 'amount' => 90000]);
        $this->order(['payment_confirmed_at' => JalaliCalendar::date(1405, 8, 30), 'amount' => 120000]);
        $this->order(['payment_confirmed_at' => $now->addSecond(), 'amount' => 999998]);
        $this->order(['setting_id' => 2, 'payment_confirmed_at' => $now, 'amount' => 999997]);
        $this->order(['receipt_submitted_at' => $now, 'amount' => 999996]);

        $report = new UserBotFinanceReport();
        [$today, $buttons] = $report->render(1, UserBotFinanceReport::MENU, $now);
        self::assertStringContainsString('🛒 اکانت جدید: <b>۱</b>', $today);
        self::assertStringContainsString('🔄 تمدید اکانت: <b>۱</b>', $today);
        self::assertStringContainsString('۳۱۰٬۰۰۰ تومان', $today);
        self::assertStringNotContainsString('۳۱۰٬۰۱۳', $today);
        self::assertContains('userbot_fin:months', array_column(array_merge(...$buttons), 'callback_data'));

        [$months, $monthButtons] = $report->render(1, 'userbot_fin:months', $now);
        self::assertCount(12, array_filter(array_merge(...$monthButtons), fn ($button) => str_contains($button['callback_data'], 'summary:14')));
        self::assertSame(12, substr_count($months, '🛒 اکانت جدید:'));
        self::assertSame(12, substr_count($months, '🔄 تمدید اکانت:'));
        self::assertSame(12, substr_count($months, '➕ خرید ترافیک:'));
        self::assertSame(11, substr_count($months, '━━━━━━━━━━━━━━━'));
        self::assertStringContainsString('۴۰۰٬۰۰۰ تومان', $months);
        self::assertStringContainsString('۱۲۰٬۰۰۰ تومان', $months);
        self::assertLessThan(4096, mb_strlen(strip_tags($months)));

        [$days, $dayButtons] = $report->render(1, 'userbot_fin:days:1405-09', $now);
        self::assertSame(10, substr_count($days, '💰 جمع مبلغ فروش:'));
        self::assertStringContainsString('۳۱۰٬۰۰۰ تومان', $days);
        self::assertStringContainsString('۹۰٬۰۰۰ تومان', $days);
        self::assertContains('userbot_fin:days:1405-09:2', array_column(array_merge(...$dayButtons), 'callback_data'));
        self::assertNull($report->render(1, 'userbot_fin:summary:1405-09-21', $now));
        self::assertNull($report->render(1, 'userbot_fin:orders:1399-01-01', $now));

        self::assertNull($report->render(1, 'userbot_fin:compare:daily', $now));
        $labels = array_column(array_merge(...$buttons), 'text', 'callback_data');
        self::assertSame('سفارش‌ها', $labels['userbot_fin:orders:today']);
        self::assertArrayNotHasKey('userbot_fin:compare:daily', $labels);
        self::assertSame('آذر', $monthButtons[0][0]['text']);
        self::assertCount(2, $monthButtons[0]);
        self::assertSame('۲۰', $dayButtons[0][0]['text']);
    }

    public function test_order_details_keep_payment_and_fulfillment_separate_and_scope_the_buyer(): void
    {
        $now = JalaliCalendar::date(1405, 9, 20)->setTime(15, 0);
        DB::table('user_bot_sessions')->insert([
            ['id' => 11, 'setting_id' => 1, 'telegram_user_id' => '88993344', 'telegram_username' => null],
            ['id' => 22, 'setting_id' => 2, 'telegram_user_id' => '1234567', 'telegram_username' => 'other_bot'],
        ]);
        DB::table('v2_user')->insert(['email' => 'demo-sub@sb.com', 'service_type' => 'wireguard']);
        $new = $this->order(['account_email' => 'old-login@sb.com', 'payment_confirmed_at' => $now, 'session_id' => 11,
            'payload' => json_encode(['selected_plan' => ['title' => 'طرح ویژه', 'service_type' => 'wireguard'],
                'offer_title' => 'روز مادر'])]);
        $reserved = $this->order(['order_type' => 'renew_account', 'account_email' => 'demo-sub@sb.com',
            'payment_confirmed_at' => $now, 'session_id' => 22, 'status' => 'done',
            'payload' => json_encode(['offer_title' => 'جشنوارهٔ روز مادر'])]);
        DB::table('speedbox_subscription_reservations')->insert(['bot_order_id' => $reserved, 'state' => 'reserved']);
        $report = new UserBotFinanceReport();
        [$before] = $report->render(1, 'userbot_fin:orders:today', $now);
        self::assertStringContainsString('وضعیت پرداخت: <b>تأیید شده</b>', $before);
        self::assertStringContainsString('وضعیت سفارش: <b>در انتظار ساخت</b>', $before);
        self::assertStringContainsString('وضعیت سفارش: <b>رزرو شده</b>', $before);
        self::assertSame(1, substr_count($before, '🏷 جشنواره: <b>روز مادر</b>'));
        self::assertSame(1, substr_count($before, '🏷 جشنواره: <b>جشنوارهٔ روز مادر</b>'));
        self::assertStringContainsString('نام کاربری اکانت: <code>demo-sub-sb</code>', $before);
        self::assertStringContainsString('نام کاربری اکانت: <code>—</code>', $before);
        self::assertStringContainsString('طرح: <b>طرح ویژه</b>', $before);
        self::assertStringContainsString('سرویس: <b>WireGuard</b>', $before);
        self::assertStringContainsString('شناسه ۸۸۹۹۳۳۴۴', $before);
        self::assertStringNotContainsString('other_bot', $before);
        self::assertStringNotContainsString('old-login', $before);

        DB::table('user_bot_orders')->where('id', $new)->update(['status' => 'done', 'approved_at' => $now->addDay(),
            'payload' => json_encode(['created_user' => ['email' => 'created@sb.com'], 'telegram_username' => 'sample_buyer'])]);
        [$after] = $report->render(1, 'userbot_fin:orders:yesterday', $now->addDay());
        self::assertStringContainsString('وضعیت سفارش: <b>انجام شده</b>', $after);
        self::assertStringContainsString('created-sb', $after);
        self::assertStringContainsString('@sample_buyer', $after);
        [$today] = $report->render(1, 'userbot_fin:orders:today', $now->addDay());
        self::assertStringContainsString('هیچ سفارشی با پرداخت تأییدشده', $today);
    }

    public function test_migration_backfills_first_provable_payment_and_ignores_unpaid_receipts(): void
    {
        Schema::table('user_bot_orders', function (Blueprint $table) {
            $table->dropColumn('payment_confirmed_at');
        });
        $a = $this->order(['status' => 'done', 'approved_at' => '2026-12-11 11:00:00', 'card_sms_paid_at' => '2026-12-11 12:00:00']);
        $b = $this->order(['status' => 'card_retry_pending', 'card_sms_paid_at' => '2026-12-11 09:00:00']);
        $c = $this->order(['payment_method' => 'crypto', 'status' => 'crypto_retry_pending', 'crypto_paid_at' => '2026-12-11 10:00:00']);
        $d = $this->order(['receipt_submitted_at' => '2026-12-11 08:00:00']);
        $migration = require __DIR__.'/../../database/migrations/2026_12_12_000001_add_payment_confirmation_to_user_bot_orders.php';
        $migration->up();
        $migration->up();
        $times = DB::table('user_bot_orders')->pluck('payment_confirmed_at', 'id');
        self::assertSame('2026-12-11 11:00:00', $times[$a]);
        self::assertSame('2026-12-11 09:00:00', $times[$b]);
        self::assertSame('2026-12-11 10:00:00', $times[$c]);
        self::assertNull($times[$d]);
        self::assertTrue(Schema::hasIndex('user_bot_orders', 'user_bot_orders_setting_payment_confirmed_index'));
    }

    public function test_card_and_crypto_confirmation_survive_failed_fulfillment_and_keep_the_first_timestamp(): void
    {
        $now = JalaliCalendar::date(1405, 9, 20)->setTime(23, 59);
        \Illuminate\Support\Carbon::setTestNow($now);
        $processor = Mockery::mock(UserBotOrderProcessor::class);
        $processor->shouldReceive('approve')->andReturn(['ok' => false, 'message' => 'اکانت ساخته نشد']);
        $this->app->instance(UserBotOrderProcessor::class, $processor);
        $card = new UserBotCardOrderApprovalService();
        $ids = [];
        foreach (['manual', 'ai', 'sms'] as $source) {
            $ids[] = $id = $this->order();
            self::assertFalse($card->approve($id, $source)['ok']);
            self::assertSame($now->toDateTimeString(), UserBotOrder::findOrFail($id)->payment_confirmed_at->toDateTimeString());
        }
        \Illuminate\Support\Carbon::setTestNow($now->addDay());
        self::assertFalse($card->approve($ids[0], 'manual')['ok']);
        self::assertSame($now->toDateTimeString(), UserBotOrder::findOrFail($ids[0])->payment_confirmed_at->toDateTimeString());

        $crypto = new ReflectionMethod(UserBotCryptoOrderVerifier::class, 'fulfillPaidOrder');
        $verifier = new UserBotCryptoOrderVerifier();
        $transaction = ['tx_hash' => 'chain-payment', 'network' => 'BEP20', 'amount' => 2];
        $id = $this->order(['payment_method' => 'crypto', 'status' => 'crypto_pending', 'crypto_network' => 'BEP20']);
        $duplicate = $this->order(['payment_method' => 'crypto', 'status' => 'crypto_pending', 'crypto_network' => 'BEP20']);
        self::assertSame('retry_pending', $crypto->invoke($verifier, $id, $transaction)['state']);
        self::assertSame('duplicate', $crypto->invoke($verifier, $duplicate, $transaction)['state']);
        self::assertNull(UserBotOrder::findOrFail($duplicate)->payment_confirmed_at);
        self::assertSame($now->addDay()->toDateTimeString(), UserBotOrder::findOrFail($id)->payment_confirmed_at->toDateTimeString());
    }

    public function test_history_crosses_jalali_year_and_excludes_future_months(): void
    {
        $now = JalaliCalendar::date(1405, 1, 31)->setTime(16, 40);
        $periods = new UserBotFinancePeriods($now);
        self::assertCount(29, $periods->days('1404-12'));
        self::assertCount(31, $periods->days('1405-01'));
        self::assertNull($periods->resolve('1405-02'));
        self::assertSame('1404-12', array_keys($periods->months())[1]);
    }

    public function test_webhook_limits_the_protected_report_to_the_owner_in_manager_mode(): void
    {
        $this->app->instance(Factory::class, new Factory());
        Http::fake([
            '*/editMessageText' => Http::sequence()->push(['ok' => true])->push([
                'ok' => false, 'description' => 'Bad Request: message is not modified',
            ], 400)->push(['ok' => true])->push(['ok' => true]),
            '*' => Http::response(['ok' => true]),
        ]);
        $response = Mockery::mock(ResponseFactory::class);
        $response->shouldReceive('json')->andReturnUsing(fn ($data) => new JsonResponse($data));
        $this->app->instance(ResponseFactory::class, $response);
        DB::table('user_bot_settings')->insert([
            ['id' => 1, 'owner_type' => 'admin', 'owner_id' => 10, 'owner_telegram_chat_id' => '101',
                'bot_token' => 'admin-fixture', 'webhook_secret' => 'admin-secret', 'is_enabled' => true],
            ['id' => 2, 'owner_type' => 'partner', 'owner_id' => 20, 'owner_telegram_chat_id' => '202',
                'bot_token' => 'partner-fixture', 'webhook_secret' => 'partner-secret', 'is_enabled' => true],
        ]);
        DB::table('user_bot_sessions')->insert([
            ['setting_id' => 1, 'telegram_chat_id' => '101', 'state' => 'manager'],
            ['setting_id' => 2, 'telegram_chat_id' => '202', 'state' => 'manager'],
        ]);
        $now = JalaliCalendar::date(1405, 9, 20)->setTime(14, 15);
        CarbonImmutable::setTestNow($now);
        $this->order(['payment_confirmed_at' => $now, 'amount' => 155000]);
        $this->order(['setting_id' => 2, 'payment_confirmed_at' => $now, 'amount' => 255000]);

        $controller = new UserBotWebhookController();
        $send = function (string $type, int $owner, int $chat, int $actor, string $mode, bool $callback, string $action = 'months') use ($controller) {
            $message = ['message_id' => 5, 'chat' => ['id' => $chat, 'type' => $mode],
                'from' => ['id' => $actor], 'text' => UserBotFinanceReport::MENU];
            $update = $callback
                ? ['callback_query' => ['id' => 'test', 'from' => ['id' => $actor], 'message' => $message, 'data' => UserBotFinanceReport::CALLBACK.$action]]
                : ['message' => $message];
            $result = $controller->handle(Request::create('/webhook', 'POST', $update), $type, $owner, "{$type}-secret");
            self::assertSame(200, $result->getStatusCode());
        };

        $send('admin', 10, 101, 101, 'private', false);
        $send('partner', 20, 202, 202, 'private', false);
        $send('partner', 20, 202, 202, 'private', true);
        $send('partner', 20, 202, 202, 'private', true);
        $send('partner', 20, 202, 202, 'private', true, 'summary:yesterday');
        $send('partner', 20, 202, 202, 'private', true, 'orders:today');
        $send('partner', 20, 202, 101, 'private', true);
        $send('partner', 20, 202, 202, 'group', true);
        DB::table('user_bot_sessions')->where('setting_id', 2)->update(['state' => null]);
        $send('partner', 20, 202, 202, 'private', true);

        $messages = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage'))->values();
        self::assertCount(2, $messages);
        self::assertTrue($messages[0][0]['protect_content']);
        $this->assertConsistentRtl($messages[0][0]['text']);
        self::assertStringContainsString('۱۵۵٬۰۰۰ تومان', $messages[0][0]['text']);
        self::assertStringNotContainsString('۲۵۵٬۰۰۰ تومان', $messages[0][0]['text']);
        self::assertStringContainsString('۲۵۵٬۰۰۰ تومان', $messages[1][0]['text']);

        $edited = Http::recorded(fn ($request) => str_ends_with($request->url(), '/editMessageText'))->values();
        self::assertCount(4, $edited);
        self::assertStringContainsString('روند فروش ماهانه', $edited[0][0]['text']);
        $this->assertConsistentRtl($edited[0][0]['text']);
        self::assertStringContainsString('۲۵۵٬۰۰۰ تومان', $edited[0][0]['text']);
        self::assertStringContainsString('دیروز', $edited[2][0]['text']);
        $this->assertConsistentRtl($edited[2][0]['text']);
        self::assertStringContainsString('<b>سفارش‌ها</b>', $edited[3][0]['text']);
        $this->assertConsistentRtl($edited[3][0]['text']);
    }

    private function assertConsistentRtl(string $message): void
    {
        $rtl = "\u{200F}";
        foreach (explode("\n", $message) as $line) {
            if ($line !== '') {
                self::assertStringStartsWith($rtl, $line);
                self::assertStringEndsWith($rtl, $line);
            }
        }
    }

    private function order(array $extra = []): int
    {
        return DB::table('user_bot_orders')->insertGetId($extra + [
            'setting_id' => 1, 'order_type' => 'buy_account', 'amount' => 100000,
            'payment_method' => 'card', 'status' => 'pending',
        ]);
    }

    private function schema(): void
    {
        Schema::create('user_bot_orders', function (Blueprint $table) {
            $table->id();
            $table->integer('setting_id');
            $table->integer('session_id')->nullable();
            $table->integer('amount');
            $table->integer('card_sms_payable_amount')->nullable();
            $table->integer('card_processing_attempts')->default(0);
            foreach (['order_type', 'order_code', 'account_email', 'plan_key', 'payment_method', 'status', 'payload',
                         'card_processing_token', 'card_processing_source', 'card_processing_error', 'card_sms_match_key',
                         'crypto_tx_hash', 'crypto_network', 'crypto_amount', 'crypto_meta'] as $field) {
                $table->text($field)->nullable();
            }
            foreach (['approved_at', 'payment_confirmed_at', 'card_sms_paid_at', 'crypto_paid_at',
                         'receipt_submitted_at', 'card_processing_started_at'] as $field) {
                $table->timestamp($field)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('user_bot_sessions', function (Blueprint $table) {
            $table->id();
            $table->integer('setting_id');
            $table->string('telegram_chat_id')->nullable();
            $table->string('telegram_user_id')->nullable();
            $table->string('telegram_username')->nullable();
            $table->string('state')->nullable();
            $table->timestamps();
        });
        Schema::create('user_bot_settings', function (Blueprint $table) {
            $table->id();
            $table->string('owner_type');
            $table->integer('owner_id');
            $table->string('owner_telegram_chat_id');
            $table->string('bot_token');
            $table->string('webhook_secret');
            $table->boolean('is_enabled');
        });
        Schema::create('speedbox_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->string('bot_key');
            $table->string('request_key');
        });
        Schema::create('speedbox_subscription_reservations', function (Blueprint $table) {
            $table->id();
            $table->integer('bot_order_id');
            $table->string('state');
        });
        Schema::create('v2_user', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('service_type');
        });
        Schema::create('speedbox_crypto_payment_claims', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('network');
            $table->string('tx_hash');
            $table->string('owner_type')->nullable();
            $table->integer('owner_id')->nullable();
            $table->timestamps();
        });
        Schema::create('panel_crypto_topups', function (Blueprint $table) {
            $table->id();
            $table->string('network');
            $table->string('tx_hash');
            $table->string('status');
            $table->timestamp('paid_at')->nullable();
        });
    }
}
