<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\{UserBotOfferController, UserBotSettingsController, UserBotWebhookController};
use App\Models\{CryptoPaymentOption, UserBotOffer, UserBotOrder, UserBotPlan, UserBotSession, UserBotSetting};
use App\Services\CryptoRateService;
use App\Services\UserBot\{UserBotKeyboard, UserBotOfferChanged, UserBotOffers, UserBotOrderDeliveryService};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Tests\TestCase;

final class UserBotOffersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->app['migration.repository']->createRepository();
        $migrations = [
            '2026_06_06_000001_create_user_bot_tables.php',
            '2026_06_06_161421_add_group_name_to_user_bot_plans_table.php',
            '2026_06_06_165044_add_order_code_to_user_bot_orders_table.php',
            '2026_06_22_120000_add_crypto_payment_to_user_bot_orders.php',
            '2026_06_22_130000_add_bsc_check_columns_to_user_bot_orders.php',
            '2026_06_23_230000_create_crypto_payment_options_table.php',
            '2026_07_26_000001_add_card_sms_auto_approve_fields.php',
            '2026_07_27_000002_create_user_bot_sms_tables.php',
            '2026_07_27_000003_add_card_processing_fields_to_user_bot_orders.php',
            '2026_12_12_000001_add_payment_confirmation_to_user_bot_orders.php',
            '2026_12_12_000001_add_public_username_to_user_bot_settings.php',
            '2026_12_13_000001_create_user_bot_offers.php',
            '2026_12_13_000002_track_user_bot_activation.php',
        ];
        app('migrator')->run(array_map(fn (string $file) => database_path('migrations/'.$file), $migrations));
        Schema::create('panel_tariff_groups', function (Blueprint $table) {
            $table->id();
            $table->string('group_type');
            $table->unsignedInteger('min_traffic_gb')->default(10);
            $table->boolean('is_default');
            $table->boolean('enable')->default(true);
        });
        Schema::create('panel_plan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tariff_group_id');
            $table->unsignedBigInteger('v2_plan_id');
            $table->string('plan_key');
            $table->integer('device_limit')->nullable();
            $table->boolean('enable')->default(true);
        });
        Schema::create('v2_plan', function (Blueprint $table) {
            $table->id();
            $table->string('service_type')->default('v2ray');
            $table->integer('device_limit')->nullable();
        });
        Schema::create('panel_users', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->unsignedTinyInteger('role');
            $table->string('partner_plan_type')->default('time');
        });
        DB::table('panel_users')->insert([
            ['id' => 1, 'email' => 'admin@example.test', 'role' => 1],
            ['id' => 2, 'email' => 'partner@example.test', 'role' => 2],
        ]);
        DB::table('panel_tariff_groups')->insert(['id' => 1, 'group_type' => 'time', 'is_default' => true]);
        DB::table('v2_plan')->insert(['id' => 1]);
        DB::table('panel_plan')->insert(['tariff_group_id' => 1, 'v2_plan_id' => 1, 'plan_key' => '1m']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 123]])]);
    }

    public function test_only_eligible_prices_compete_with_a_code_and_capacity_isolated_per_bot(): void
    {
        $setting = $this->bot();
        $other = $this->bot(2);
        $buyer = $this->buyer($setting, 10);
        $offer = $this->offer($setting);
        $private = $this->offer($setting, ['percent' => 30, 'code' => 'SAVE30']);
        $limited = $this->offer($setting, ['code' => 'SAVE20', 'capacity' => 2]);
        $this->offer($other, ['percent' => 99]);
        $this->offer($setting, ['mode' => 'paused', 'percent' => 99]);
        $this->offer($setting, ['starts_at' => now()->addHour(), 'percent' => 99]);

        $pricing = app(UserBotOffers::class);
        self::assertSame($offer->id, $pricing->quote($setting, $buyer, '1m', 1)['id']);
        $quote = $pricing->quote($setting, $buyer, '1m', 1, 'SAVE30');
        self::assertSame($private->id, $quote['id']);
        self::assertSame(700, $quote['amount']);
        self::assertSame(1000, $quote['base']);
        self::assertNull($pricing->quote($setting, $buyer, 'unknown', 1));
        self::assertSame('invalid', $pricing->quote($setting, $buyer, '1m', 1, 'UNKNOWN')['code_error']);
        $equal = $pricing->quote($setting, $buyer, '1m', 1, 'SAVE20');
        self::assertSame($offer->id, $equal['id']);
        self::assertTrue($equal['matched_code']);
        self::assertFalse($equal['uses_code']);

        UserBotOrder::create(['setting_id' => $setting->id, 'session_id' => $buyer->id,
            'offer_id' => $private->id, 'order_type' => 'buy_account', 'status' => 'pending', 'amount' => 700]);
        self::assertSame($offer->id, $pricing->quote($setting, $buyer, '1m', 1, 'SAVE30')['id']);
        self::assertSame(['sold' => 0, 'pending' => 1, 'remaining' => 0], $pricing->statistics($private));
        UserBotOrder::create(['setting_id' => $setting->id, 'session_id' => $buyer->id,
            'offer_id' => $limited->id, 'order_type' => 'renew_account', 'status' => 'pending', 'amount' => 800]);
        self::assertSame('buyer_limit', $pricing->quote($setting, $buyer, '1m', 1, 'SAVE20')['code_error']);
    }

    public function test_manual_card_does_not_issue_a_stale_price_and_keeps_a_timely_receipt(): void
    {
        $setting = $this->bot();
        $offer = $this->offer($setting, ['title' => 'جشنوارهٔ فروش ویژه']);
        $first = $this->buyer($setting, 10);
        $second = $this->buyer($setting, 20);
        $pricing = app(UserBotOffers::class);

        foreach ([$first, $second] as $buyer) {
            $buyer->update(['state' => 'buy_select_payment_method', 'state_data' => [
                'order_type' => 'buy_account', 'selected_plan' => ['plan_key' => '1m', 'title' => 'یک ماه', 'price' => 1000],
                'offer_quote' => $pricing->quote($setting, $buyer, '1m', 1),
                'amount' => 800, 'traffic_gb' => null,
            ]]);
        }
        $this->message($setting, $first, '💳 کارت به کارت');
        $order = UserBotOrder::firstOrFail();
        self::assertSame('card_waiting_payment', $order->status);
        self::assertSame($offer->id, (int) $order->offer_id);
        self::assertSame(800, $order->amount);
        Http::assertSent(fn ($request) => str_contains($request['text'] ?? '', '۸۰۰ تومان')
            && !str_contains($request['text'], 'تأیید آنی'));
        $this->message($setting, $first, 'واریز کردم');
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/deleteMessage'));
        Http::assertSent(fn ($request) => ($request['text'] ?? '') === '📎 لطفاً تصویر رسید پرداخت را ارسال کنید.');
        $this->message($setting, $second, '💳 کارت به کارت');
        self::assertSame(1, UserBotOrder::count());
        self::assertSame(1000, $second->fresh()->state_data['amount']);

        $this->travel(29)->minutes();
        $this->message($setting, $first, '', [['file_id' => 'receipt', 'file_unique_id' => 'receipt-1']]);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/deleteMessage')
            && (int) $request['message_id'] === 123 && (string) $request['chat_id'] === (string) $first->telegram_chat_id);
        self::assertSame('pending', $order->fresh()->status);
        $receipt = app(UserBotOrderDeliveryService::class)->managerReceiptCaption($order->fresh(), $first);
        self::assertStringContainsString('مبلغ سفارش: <b>۸۰۰ تومان</b>'. "\n".'🏷 جشنوارهٔ فروش ویژه: <b>۲۰٪</b>', $receipt);
        self::assertSame('جشنوارهٔ فروش ویژه', $order->fresh()->payload['offer_title']);
        self::assertSame(20, $order->fresh()->payload['offer_percent']);
        $this->travel(5)->minutes();
        self::assertSame(0, $pricing->statistics($offer)['remaining']);
        $order->update(['status' => 'rejected']);
        self::assertSame(1, $pricing->statistics($offer)['remaining']);
    }

    public function test_volume_account_tariffs_are_selectable_and_checkout_discounts_the_full_quantity(): void
    {
        $setting = $this->bot();
        $buyer = $this->buyer($setting, 10);
        $pricing = app(UserBotOffers::class);
        $controller = app(UserBotOfferController::class);
        DB::table('panel_tariff_groups')->insert([
            ['id' => 2, 'group_type' => 'volume', 'is_default' => true],
            ['id' => 3, 'group_type' => 'volume', 'is_default' => false],
        ]);
        DB::table('panel_plan')->insert([
            ['tariff_group_id' => 2, 'v2_plan_id' => 1, 'plan_key' => 'volume_gig'],
            ['tariff_group_id' => 3, 'v2_plan_id' => 1, 'plan_key' => 'volume_gig'],
            ['tariff_group_id' => 1, 'v2_plan_id' => 1, 'plan_key' => 'gig'],
            ['tariff_group_id' => 1, 'v2_plan_id' => 1, 'plan_key' => 'test'],
        ]);
        foreach (['volume_gig' => 3000, '3_volume_gig' => 5000, 'traffic_gig' => 6000, '1_gig' => 7000, '1_test' => 100] as $key => $price) {
            UserBotPlan::create(['setting_id' => $setting->id, 'plan_key' => $key, 'title' => $key, 'price' => $price]);
        }
        $request = Request::create('/', 'POST', [
            'title' => 'روز مادر', 'scope' => 'single', 'mode' => 'active', 'activation' => 'public',
            'percent' => 25, 'plan_keys' => ['3_volume_gig'], 'capacity' => 4,
            'starts_at' => now('Asia/Tehran')->subMinute()->format('Y-m-d\TH:i'),
            'ends_at' => now('Asia/Tehran')->addHour()->format('Y-m-d\TH:i'),
        ]);
        $request->setUserResolver(fn () => (object) ['email' => 'admin@example.test']);

        $plans = array_column($controller->index($request, $pricing)->getData(true)['plans'], null, 'key');
        self::assertSame(['1m', 'volume_gig', '3_volume_gig'], array_keys($plans));
        self::assertSame(['V2Ray', 'V2Ray', 'V2Ray'], array_column($plans, 'service'));
        self::assertTrue($plans['volume_gig']['per_gb']);
        self::assertTrue($plans['3_volume_gig']['per_gb']);
        $saved = $controller->save($request, $pricing)->getData(true);
        self::assertSame('paused', $saved['state']);
        $saved = app(UserBotOfferController::class)->toggle($request, $pricing, $saved['id'])->getData(true);
        self::assertSame(['3_volume_gig'], $saved['plan_keys']);
        self::assertSame(60000, $pricing->quote($setting, $buyer, 'volume_gig', 20)['amount']);
        self::assertNull($pricing->quote($setting, $buyer, 'traffic_gig', 20));
        self::assertNull($pricing->quote($setting, $buyer, '1_gig', 20));
        self::assertNull($pricing->quote($setting, $buyer, '1_test', 1));

        $buyer->update(['state' => 'buy_waiting_volume_gb', 'state_data' => [
            'order_type' => 'buy_account', 'selected_plan' => [
                'plan_key' => '3_volume_gig', 'title' => 'اکانت حجمی', 'price' => 5000,
            ],
        ]]);
        $this->message($setting,$buyer,'۲۰');
        self::assertSame(75000, $buyer->fresh()->state_data['amount']);
        Http::assertSent(fn ($request) => isset($request['text']) && str_contains($request['text'], '۱۰۰٬۰۰۰ تومان')
            && str_contains($request['text'], '۷۵٬۰۰۰ تومان'));
        $this->message($setting,$buyer,'💳 کارت به کارت');

        $order = UserBotOrder::firstOrFail();
        self::assertSame($saved['id'], $order->offer_id);
        self::assertSame(75000, $order->amount);
        self::assertSame(20, $order->traffic_gb);
        self::assertSame('buy_account', $order->order_type);
        self::assertSame('card_waiting_payment', $order->status);
        self::assertSame(3, $pricing->statistics(UserBotOffer::findOrFail($saved['id']))['remaining']);

        $this->offer($setting, ['scope' => 'all', 'percent' => 30]);
        self::assertSame(42000, $pricing->quote($setting, $buyer, 'volume_gig', 20)['amount']);
    }

    public function test_old_fixed_campaigns_stop_pricing_and_keep_the_original_order(): void
    {
        $setting = $this->bot();
        $buyer = $this->buyer($setting, 10);
        $previous = $this->offer($setting, ['code' => 'SAVE30']);
        DB::table('user_bot_offers')->where('id', $previous->id)->update([
            'kind' => 'fixed', 'percent' => null, 'prices' => json_encode(['1m' => 500]),
        ]);
        $order = UserBotOrder::create(['setting_id' => $setting->id, 'session_id' => $buyer->id,
            'offer_id' => $previous->id, 'order_type' => 'buy_account', 'status' => 'pending', 'amount' => 500,
            'payload' => ['offer_title' => 'جشنوارهٔ قبلی']]);
        $pricing = app(UserBotOffers::class);
        $quote = $pricing->quote($setting, $buyer, '1m', 1, 'SAVE30');
        self::assertFalse($quote['has_code']);
        self::assertNull($quote['id']);
        self::assertSame(1000, $quote['amount']);

        $controller = app(UserBotOfferController::class);
        $request = Request::create('/', 'POST', [
            'title' => 'روز مادر', 'scope' => 'single', 'mode' => 'active', 'activation' => 'code',
            'code' => 'SAVE30', 'percent' => 30, 'plan_keys' => ['1m'], 'capacity' => 4,
            'starts_at' => now('Asia/Tehran')->subMinute()->format('Y-m-d\TH:i'),
            'ends_at' => now('Asia/Tehran')->addHour()->format('Y-m-d\TH:i'),
        ]);
        $request->setUserResolver(fn () => (object) ['email' => 'admin@example.test']);
        self::assertSame([], $controller->index($request, $pricing)->getData(true)['offers']);
        $saved = $controller->save($request, $pricing)->getData(true);
        self::assertSame('paused', $saved['state']);
        $saved = app(UserBotOfferController::class)->toggle($request, $pricing, $saved['id'])->getData(true);
        self::assertSame(700, $pricing->quote($setting, $buyer, '1m', 1, 'SAVE30')['amount']);
        self::assertNotSame($previous->id, $saved['id']);
        self::assertSame($previous->id, $order->fresh()->offer_id);
        self::assertSame(500, $order->fresh()->amount);
        self::assertSame('جشنوارهٔ قبلی', $order->fresh()->payload['offer_title']);
        $request->merge(['kind' => 'fixed']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $controller->save($request, $pricing);
    }

    public function test_expiry_releases_the_slot_and_invalidates_an_unpaid_quote(): void
    {
        $setting = $this->bot();
        $offer = $this->offer($setting);
        $buyer = $this->buyer($setting, 10);
        $pricing = app(UserBotOffers::class);
        $quote = $pricing->quote($setting, $buyer, '1m', 1);
        UserBotOrder::create(['setting_id' => $setting->id, 'session_id' => $buyer->id, 'offer_id' => $offer->id,
            'order_type' => 'buy_account', 'status' => 'card_waiting_payment', 'amount' => 800,
            'offer_receipt_deadline' => now()->addMinutes(30)]);
        self::assertSame(0, $pricing->statistics($offer)['remaining']);
        $this->travel(30)->minutes();
        self::assertSame(1, $pricing->statistics($offer)['remaining']);

        $offer->update(['mode' => 'paused']);
        $this->expectException(UserBotOfferChanged::class);
        DB::transaction(fn () => $pricing->confirm($setting, $buyer, ['order_type' => 'buy_account',
            'selected_plan' => ['plan_key' => '1m'], 'offer_quote' => $quote, 'amount' => 800]));
    }

    public function test_panel_saves_a_scheduled_offer_and_hides_it_from_other_sellers(): void
    {
        $admin = $this->bot();
        $this->bot(2);
        $pricing = app(UserBotOffers::class);
        $controller = app(UserBotOfferController::class);
        $payload = ['title' => 'جشنواره', 'percent' => 20, 'scope' => 'single', 'mode' => 'active',
            'activation' => 'code', 'code' => 'sale20', 'plan_keys' => ['1m'],
            'capacity' => 4, 'buyer_limit' => 1, 'starts_at' => now()->addHour()->format('Y-m-d\TH:i'),
            'ends_at' => now()->addHours(2)->format('Y-m-d\TH:i')];
        $request = Request::create('/', 'POST', $payload);
        $request->setUserResolver(fn () => (object) ['email' => 'admin@example.test']);
        $saved = $controller->save($request, $pricing)->getData(true);
        self::assertSame('paused', $saved['state']);
        $saved = app(UserBotOfferController::class)->toggle($request, $pricing, $saved['id'])->getData(true);
        self::assertSame('SALE20', $saved['code']);
        self::assertSame('percent', $saved['kind']);
        self::assertSame(20, $saved['percent']);
        self::assertSame('scheduled', $saved['state']);
        self::assertSame($admin->id, (int) UserBotOffer::findOrFail($saved['id'])->setting_id);

        $partner = Request::create('/');
        $partner->setUserResolver(fn () => (object) ['email' => 'partner@example.test']);
        self::assertSame([], $controller->index($partner, $pricing)->getData(true)['offers']);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $controller->toggle($partner, $pricing, $saved['id']);
    }

    public function test_a_single_checked_tariff_is_valid_in_selected_scope(): void
    {
        $setting = $this->bot();
        $buyer = $this->buyer($setting, 10);
        $pricing = app(UserBotOffers::class);
        $request = Request::create('/', 'POST', [
            'title' => 'روز مادر', 'kind' => 'percent', 'scope' => 'selected', 'mode' => 'active',
            'activation' => 'public', 'percent' => 20, 'plan_keys' => ['1m'], 'prices' => [],
            'capacity' => 30, 'starts_at' => now()->subMinute()->format('Y-m-d\TH:i'),
            'ends_at' => now()->addHour()->format('Y-m-d\TH:i'),
        ]);
        $request->setUserResolver(fn () => (object) ['email' => 'admin@example.test']);
        $saved = app(UserBotOfferController::class)->save($request, $pricing)->getData(true);
        self::assertSame('paused', $saved['state']);
        self::assertSame(1000, $pricing->quote($setting, $buyer, '1m', 1)['amount']);
        $saved = app(UserBotOfferController::class)->toggle($request, $pricing, $saved['id'])->getData(true);
        self::assertSame('selected', $saved['scope']);
        self::assertSame(['1m'], $saved['plan_keys']);
        self::assertSame(800, $pricing->quote($setting, $buyer, '1m', 1)['amount']);
        $edited = app(UserBotOfferController::class)->save($request, $pricing, $saved['id'])->getData(true);
        self::assertSame('paused', $edited['state']);
        self::assertSame(1000, $pricing->quote($setting, $buyer, '1m', 1)['amount']);
    }

    public function test_removing_an_offer_stops_new_quotes_and_preserves_existing_orders(): void
    {
        $setting = $this->bot();
        $buyer = $this->buyer($setting, 10);
        $this->bot(2);
        $offer = $this->offer($setting, ['code' => 'SAVE20', 'capacity' => 3, 'buyer_limit' => 2]);
        $order = UserBotOrder::create(['setting_id' => $setting->id, 'session_id' => $buyer->id,
            'offer_id' => $offer->id, 'order_type' => 'buy_account', 'status' => 'pending', 'amount' => 800]);
        $pricing = app(UserBotOffers::class);
        $controller = app(UserBotOfferController::class);
        $admin = Request::create('/');
        $admin->setUserResolver(fn () => (object) ['email' => 'admin@example.test']);
        self::assertSame($offer->id, $pricing->quote($setting, $buyer, '1m', 1, 'SAVE20')['id'] ?? null);
        self::assertSame(204, $controller->remove($admin, $offer->id)->getStatusCode());
        self::assertSame([], $controller->index($admin, $pricing)->getData(true)['offers']);
        self::assertNull($pricing->quote($setting, $buyer, '1m', 1, 'SAVE20')['id']);
        self::assertSame($offer->id, $order->fresh()->offer_id);
        self::assertSame('pending', $order->fresh()->status);
        self::assertSame(800, $order->fresh()->amount);

        $partner = Request::create('/');
        $partner->setUserResolver(fn () => (object) ['email' => 'partner@example.test']);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $controller->remove($partner, $offer->id);
    }

    public function test_crypto_order_uses_discount_for_conversion_and_reserves_the_slot(): void
    {
        $setting = $this->bot();
        $setting->update(['crypto_payment_enabled' => true]);
        $offer = $this->offer($setting);
        $buyer = $this->buyer($setting, 10);
        $pricing = app(UserBotOffers::class);
        CryptoPaymentOption::create(['context' => 'user_bot', 'owner_type' => 'admin', 'owner_id' => 1,
            'asset' => 'USDT', 'network' => 'TRC20', 'title' => 'USDT TRC20', 'wallet_address' => 'fixture-wallet',
            'enabled' => true]);
        $this->mock(CryptoRateService::class)->shouldReceive('tomanRate')->once()->with('USDT')->andReturn(100);
        $buyer->update(['state' => 'buy_select_crypto_option', 'state_data' => [
            'order_type' => 'renew_account', 'selected_plan' => ['plan_key' => '1m', 'title' => 'یک ماه', 'price' => 1000],
            'offer_quote' => $pricing->quote($setting, $buyer, '1m', 1), 'amount' => 800, 'traffic_gb' => null,
        ]]);

        $this->message($setting, $buyer, '💲 USDT - TRC20');
        $order = UserBotOrder::firstOrFail();
        self::assertSame('crypto_pending', $order->status);
        self::assertSame('renew_account', $order->order_type);
        self::assertSame($offer->id, $order->offer_id);
        self::assertSame($offer->title, $order->payload['offer_title']);
        self::assertSame(800, $order->amount);
        self::assertSame('8.000000', $order->crypto_base_amount);
        $verifier = app(\App\Services\UserBotCryptoOrderVerifier::class);
        $summary = (new \ReflectionMethod($verifier, 'ownerCryptoOrderSummary'))->invoke($verifier, $order);
        self::assertStringContainsString('🏷 جشنوارهٔ فروش ویژه: <b>۲۰٪</b>', $summary);
        self::assertSame(0, $pricing->statistics($offer)['remaining']);
        $order->update(['status' => 'done', 'payment_confirmed_at' => now()]);
        self::assertSame(['sold' => 1, 'pending' => 0, 'remaining' => 0], $pricing->statistics($offer));
    }

    public function test_renewal_code_keyboard_preserves_the_tariff_and_shares_capacity_with_buying(): void
    {
        $setting = $this->bot();
        $buyer = $this->buyer($setting, 10);
        $automatic = $this->offer($setting);
        $prices = app(UserBotOffers::class);
        $discounted = $prices->keyboardPlans($setting, $buyer, collect([['plan_key' => '1m', 'price' => 1000]]));
        self::assertStringContainsString('«۲۰٪ تخفیف»', UserBotKeyboard::plans($discounted)['keyboard'][0][0]);
        $coded = $this->offer($setting, ['title' => 'جشنواره‌ی: روز مادر', 'code' => 'SAVE30', 'percent' => 30]);
        $plan = ['plan_key' => '1m', 'title' => 'یک ماه', 'price' => 1000, 'has_offer' => true];
        $buyer->update(['state' => 'renew_select_plan', 'state_data' => ['plans' => [$plan]]]);
        $tariff = UserBotKeyboard::plans([$plan])['keyboard'][0][0];
        self::assertStringContainsString('۱٬۰۰۰ تومان «جشنواره»', $tariff);
        $this->message($setting, $buyer, $tariff);
        self::assertSame($automatic->id, $buyer->fresh()->state_data['offer_quote']['id']);
        self::assertSame('buy_waiting_offer_code', $buyer->fresh()->state);
        Http::assertSent(fn ($request) => isset($request['text']) && str_contains($request['text'], 'کد تخفیف را وارد کنید')
            && array_merge(...$request['reply_markup']['keyboard']) === ['کد تخفیف ندارم', '⬅️ بازگشت']);
        $this->message($setting, $buyer, 'کد تخفیف ندارم');
        self::assertSame('buy_select_payment_method', $buyer->fresh()->state);
        self::assertSame('1m', $buyer->fresh()->state_data['selected_plan']['plan_key']);
        self::assertSame(800, $buyer->fresh()->state_data['amount']);

        $buyer->refresh()->update(['state' => 'renew_select_plan', 'state_data' => ['plans' => [$plan]]]);
        $this->message($setting, $buyer, $tariff);
        self::assertSame('buy_waiting_offer_code', $buyer->fresh()->state);
        $this->message($setting, $buyer, 'SAVE30');
        Http::assertSent(fn ($request) => isset($request['text']) && str_contains($request['text'], 'کد تخفیف اعمال شد.')
            && str_contains($request['text'], '🏷 <b>جشنواره‌ی: روز مادر</b>')
            && str_contains($request['text'], 'مبلغ قابل پرداخت: <b>۷۰۰ تومان</b>') && isset($request['reply_markup']['keyboard']));
        self::assertSame(700, $buyer->fresh()->state_data['amount']);
        self::assertSame('buy_select_payment_method', $buyer->fresh()->state);
        self::assertSame('1m', $buyer->fresh()->state_data['selected_plan']['plan_key']);
        self::assertSame(700, $buyer->fresh()->state_data['amount']);
        $this->message($setting, $buyer, '💳 کارت به کارت');
        $order = UserBotOrder::firstOrFail();
        self::assertSame('renew_account', $order->order_type);
        self::assertSame($coded->id, $order->offer_id);
        self::assertSame(700, $order->amount);
        $coded->update(['title' => 'عنوان تازه']);
        self::assertSame('جشنواره‌ی: روز مادر', $order->fresh()->payload['offer_title']);
        $nextBuyer = $this->buyer($setting, 20);
        $pricing = app(UserBotOffers::class);
        self::assertSame('sold_out', $pricing->quote($setting, $nextBuyer, '1m', 1, 'SAVE30')['code_error']);
        self::assertFalse($pricing->quote($setting, $nextBuyer, '1m', 1)['has_code']);

        $this->travel(31)->minutes();
        $this->message($setting, $buyer, '', [['file_id' => 'receipt', 'file_unique_id' => 'expired-renewal']]);
        self::assertSame('expired', $order->fresh()->status);
        Http::assertSent(fn ($request) => isset($request['text']) && str_contains($request['text'], 'مهلت ارسال رسید این سفارش به پایان رسیده است.'));
        self::assertTrue($pricing->quote($setting, $nextBuyer, '1m', 1)['has_code']);
    }

    public function test_sms_card_request_preserves_the_discounted_renewal_amount_and_campaign_title(): void
    {
        Schema::create('panel_wallet_card_topups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payable_amount_irt');
            $table->string('sms_match_key')->nullable();
            $table->timestamps();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('sms_paid_at')->nullable();
        });
        $setting = $this->bot();
        $setting->update(['card_sms_auto_approve_enabled' => true]);
        $buyer = $this->buyer($setting, 10);
        $offer = $this->offer($setting);
        $plan = ['plan_key' => '1m', 'title' => 'یک ماه', 'price' => 1000];
        $buyer->update(['state' => 'buy_select_payment_method', 'state_data' => [
            'order_type' => 'renew_account', 'selected_plan' => $plan, 'traffic_gb' => null,
            'offer_quote' => app(UserBotOffers::class)->quote($setting, $buyer, '1m', 1), 'amount' => 800,
        ]]);

        $this->message($setting, $buyer, '💳 کارت به کارت');
        $order = UserBotOrder::firstOrFail();
        self::assertSame('renew_account', $order->order_type);
        self::assertSame($offer->id, $order->offer_id);
        self::assertSame($offer->title, $order->payload['offer_title']);
        self::assertSame(800, $order->amount);
        self::assertSame(800 + $order->card_sms_unique_extra, $order->card_sms_payable_amount);
        $payment = Http::recorded(fn ($r) => str_contains($r['text'] ?? '', 'تأیید آنی پرداخت'))->sole()[0]['text'];
        self::assertStringContainsString('<code>'.($order->card_sms_payable_amount * 10).'</code> ریال', $payment);
        self::assertStringContainsString('تمدید اکانت', $payment);
        self::assertStringContainsString('رزرو سهمیه جشنواره', $payment);
        self::assertStringContainsString('۵ دقیقه', $payment);
        self::assertStringNotContainsString('تومان', $payment);
        self::assertStringNotContainsString('مبلغ اصلی', $payment);
        $before = $buyer->fresh()->state_data;
        $this->message($setting, $buyer, 'پرداخت کردم');
        $this->message($setting, $buyer, '', [], ['file_id' => 'other', 'mime_type' => 'text/plain']);
        Http::assertSent(fn ($r) => str_contains($r['text'] ?? '', 'PDF'));
        self::assertSame('card_waiting_payment', $order->fresh()->status);
        self::assertSame($before, $buyer->fresh()->state_data);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/deleteMessage'));
        Http::assertSent(fn ($r) => str_contains($r['text'] ?? '', 'مبلغ دقیق اعلام‌شده')
            && str_contains($r['text'], 'تصویر رسید') && !str_contains($r['text'], '۵ دقیقه'));
        $this->message($setting, $buyer, '⬅️ بازگشت');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/deleteMessage') && (int) $r['message_id'] === 123);
    }

    public function test_campaign_access_opens_after_registration_and_remains_after_switching_off(): void
    {
        config(['app.url' => 'https://panel.example.test']);
        $bot = $this->bot();
        $bot->update(['activation_state' => null, 'is_enabled' => false,
            'card_number' => '1234567812345678', 'card_holder' => 'مالک ربات']);
        $access = app(UserBotOfferController::class);
        $settings = app(UserBotSettingsController::class);
        $request = Request::create('/campaigns');
        $request->setUserResolver(fn () => (object) ['email' => 'admin@example.test']);
        $change = function (bool $enabled) use ($request, $settings) {
            $request->merge(['field' => 'is_enabled', 'value' => $enabled]);
            $settings->toggleSetting($request);
        };
        self::assertFalse($access->access($request)->getData(true)['available']);

        $change(true);
        self::assertFalse($access->access($request)->getData(true)['available']);
        $change(false);
        $settings->setWebhook($request);
        self::assertFalse($access->access($request)->getData(true)['available']);
        $change(true);
        self::assertSame(['available' => true, 'active' => true, 'growth_preview' => false], $access->access($request)->getData(true));
        $change(false);
        self::assertSame(['available' => true, 'active' => false, 'growth_preview' => false], $access->access($request)->getData(true));
        $settings->deleteWebhook($request);
        self::assertFalse($access->access($request)->getData(true)['available']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $access->index($request, app(UserBotOffers::class));
    }

    public function test_activation_migration_recognizes_existing_bots_and_ignores_token_only_drafts(): void
    {
        $active = $this->bot();
        $paused = $this->bot(2);
        $paused->update(['is_enabled' => false]);
        $this->buyer($paused, 20);
        $draft = UserBotSetting::create([
            'owner_type' => 'partner', 'owner_id' => 3, 'bot_token' => 'another-fixture-token',
            'webhook_secret' => 'draft-webhook-secret', 'is_enabled' => false,
        ]);

        $migration = require database_path('migrations/2026_12_13_000002_track_user_bot_activation.php');
        $migration->down();
        $migration->up();

        self::assertTrue($active->fresh()->campaignsAvailable());
        self::assertTrue($paused->fresh()->campaignsAvailable());
        self::assertFalse($draft->fresh()->campaignsAvailable());
    }

    private function bot(int $owner = 1): UserBotSetting
    {
        $bot = UserBotSetting::create(['owner_type' => $owner === 1 ? 'admin' : 'partner', 'owner_id' => $owner,
            'bot_token' => 'fixture-token', 'webhook_secret' => 'fixture-secret', 'active_users_only' => false,
            'is_enabled' => true, 'activation_state' => 'activated']);
        UserBotPlan::create(['setting_id' => $bot->id, 'plan_key' => '1m', 'title' => 'یک ماه', 'price' => 1000]);
        return $bot;
    }

    private function offer(UserBotSetting $setting, array $attributes = []): UserBotOffer
    {
        return UserBotOffer::create($attributes + ['setting_id' => $setting->id, 'title' => 'فروش ویژه',
            'mode' => 'active', 'percent' => 20, 'scope' => 'all',
            'plan_keys' => [], 'capacity' => 1, 'buyer_limit' => 1, 'starts_at' => now()->subMinute(),
            'ends_at' => now()->addHours(3)]);
    }

    private function buyer(UserBotSetting $setting, int $chat): UserBotSession
    {
        return UserBotSession::create(['setting_id' => $setting->id, 'telegram_chat_id' => (string) $chat]);
    }

    private function message(UserBotSetting $setting, UserBotSession $buyer, string $text, array $photo = [], ?array $document = null): void
    {
        $message = ['chat' => ['id' => $buyer->telegram_chat_id, 'type' => 'private'],
            'from' => ['id' => $buyer->telegram_chat_id], 'text' => $text, 'photo' => $photo, 'document' => $document];
        app(UserBotWebhookController::class)->handle(Request::create('/', 'POST', ['message' => $message]),
            $setting->owner_type, $setting->owner_id, $setting->webhook_secret);
    }
}
