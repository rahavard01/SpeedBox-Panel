<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Admin\DashboardAdminController;
use App\Http\Controllers\Api\BillingController;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdminFinanceReportsTest extends ReservationTestCase
{
    public function test_panel_codes_include_admins_and_statements_filter_by_transaction_owner(): void
    {
        $this->record(1, 'wallet_topup_card', 250);
        $this->record(2, 'wallet_topup_card', 500);

        $billing = app(BillingController::class);
        $this->assertEqualsCanonicalizing(['admin', 'rep'], $billing->panelCodes()->getData(true));
        $this->assertCount(2, $billing->all(Request::create('/transactions'))->getData(true));

        $rows = $billing->all(Request::create('/transactions', 'GET', ['panel_code' => 'admin']))->getData(true);
        $this->assertSame([500], array_column($rows, 'amount'));
    }

    public function test_filtered_deposit_sum_covers_all_pages_and_previous_month(): void
    {
        Schema::table('panel_users', fn (Blueprint $table) => $table->string('name')->nullable());
        $this->travelTo(Carbon::parse('2026-12-11 12:00:00', 'Asia/Tehran'));

        $this->record(1, 'wallet_topup_card', 250);
        $this->record(1, 'wallet_topup_crypto', 450);
        $this->record(1, 'wallet_topup_card', 125, date: '2026-11-10 10:00:00');
        $this->record(2, 'wallet_topup_card', 500);

        $dashboard = app(DashboardAdminController::class);
        $params = ['metric' => 'deposits', 'period' => 'current_month', 'per_page' => 1, 'panel_code' => 'rep', 'months' => 2];
        $details = $dashboard->details(Request::create('/dashboard/details', 'GET', $params))->getData(true);
        $this->assertSame(['rep'], array_column($details['data'], 'panel_code'));
        $this->assertSame(2, $details['meta']['total']);
        $this->assertSame(700, $details['meta']['total_amount']);

        $trend = $dashboard->monthlyTrend(Request::create('/dashboard/monthly-trend', 'GET', $params))->getData(true);
        $this->assertSame([700, 125], array_column($trend['data'], 'total'));

        unset($params['panel_code']);
        $details = $dashboard->details(Request::create('/dashboard/details', 'GET', $params))->getData(true);
        $this->assertSame(1200, $details['meta']['total_amount']);
    }

    public function test_today_and_monthly_user_counts_are_filtered_by_panel(): void
    {
        Schema::table('panel_users', fn (Blueprint $table) => $table->string('name')->nullable());
        $this->travelTo(Carbon::parse('2026-12-11 12:00:00', 'Asia/Tehran'));

        $dashboard = app(DashboardAdminController::class);

        foreach (['new_users' => 'account_purchase', 'renewals' => 'account_extend'] as $metric => $type) {
            $this->record(1, $type, -100, quantity: 2);
            $this->record(1, $type, -100, quantity: 3, date: '2026-12-10 10:00:00');
            $this->record(2, $type, -100, quantity: 6);

            $params = ['metric' => $metric, 'period' => 'today', 'panel_code' => 'rep', 'months' => 1];
            $details = $dashboard->details(Request::create('/dashboard/details', 'GET', $params))->getData(true);
            $this->assertSame(['rep', 'rep'], array_column($details['data'], 'panel_code'));
            $this->assertSame(2, $details['meta']['total']);

            $trend = $dashboard->monthlyTrend(Request::create('/dashboard/monthly-trend', 'GET', $params))->getData(true);
            $this->assertSame(5, $trend['data'][0]['total']);
        }
    }

    private function record(int $owner, string $type, int $amount, int $quantity = 1, string $date = '2026-12-11 10:00:00'): void
    {
        DB::table('panel_transactions')->insert([
            'panel_user_id' => $owner,
            'performed_by_role' => 1,
            'type' => $type,
            'direction' => $amount > 0 ? 'credit' : 'debit',
            'amount' => $amount,
            'quantity' => $quantity,
            'status' => 'success',
            'created_at' => $date,
        ]);
    }
}
