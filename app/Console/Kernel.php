<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use App\Services\AnnouncementDueRunner;
use App\Services\SmartDnsAsn;
use App\Services\SmartDnsProxyPilot;
use App\Services\TelegramBroadcast\BroadcastWorker;
use App\Services\V2UserExpiryRunner;  // ← ایمپورت درست است
use App\Services\BotPaymentMessageCleanupRunner;
use App\Services\ReceiptAiAutoApproveRunner;
use App\Services\UserBot\UserBotCardProcessingRecoveryRunner;
use App\Services\UserBot\UserBotExpiryWarningRunner;
use App\Services\UserBot\UserBotTrafficWarningRunner;
use App\Services\UserBot\UserBotTelegramDeliveryRetryRunner;
use App\Services\UserBot\UserBotSmsEventCleanupRunner;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->call(fn () => \App\Services\Store\Store::expire())
            ->everyMinute()->name('store:expire')->withoutOverlapping(5);
        $schedule->command('store:prices')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
        $schedule->command('growth:partners')->everyMinute()->withoutOverlapping(10)->runInBackground();
        $schedule->command('growth:settle')->everyMinute()->withoutOverlapping(10)->runInBackground();
        $schedule->call(fn () => \App\Services\OperatorFilters::schedule())
            ->everyMinute()->name('nodes:operator-filters')->withoutOverlapping();
        $schedule->job(new \App\Jobs\ObserveOperatorFilters)
            ->everyMinute()->name('nodes:observe-operator-filters');
        $schedule->call(fn () => app(\App\Services\WireGuardService::class)->tick())
            ->everyMinute()->name('wireguard:sync')->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\OutlineService::class)->tick())
            ->everyMinute()->name('outline:sync')->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\SmartDnsService::class)->tick())
            ->everyMinute()->name('smartdns:sync')->withoutOverlapping(1);
        $schedule->command('smartdns:refresh-ingress-access')
            ->everyMinute()->runInBackground();
        $schedule->command('smartdns:sync-asn')
            ->everyFiveMinutes()->when($this->ifWorkDue(fn () => SmartDnsAsn::candidates()->exists()))
            ->runInBackground();
        $schedule->command('smartdns:refresh-knowledge')->everyFiveMinutes()->runInBackground();
        $schedule->command('smartdns:sync-proxy')
            ->everyMinute()->when($this->ifWorkDue(fn () => SmartDnsProxyPilot::pendingSync()->exists()))
            ->runInBackground();
        $schedule->call(fn () => app(\App\Services\SmartDnsLab::class)->prune())->everyFifteenMinutes();
        $schedule->call(fn () => app(\App\Services\IpsecService::class)->tick())
            ->everyMinute()->name('ipsec:sync')->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\AnyConnectService::class)->tick())
            ->everyMinute()->name('anyconnect:sync')->withoutOverlapping();
        $schedule->call(fn () => \App\Services\VpnCleanup::dispatchDue())
            ->everyMinute()->name('vpn:cleanup')->withoutOverlapping(2);
        $schedule->call(fn () => app(\App\Services\VpnTransferService::class)->resumeInterrupted())
            ->everyFiveMinutes()->name('vpn:recover-transfers')->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\AnyConnectService::class)->pollOnline())
            ->everyFiveSeconds()->name('anyconnect:online')->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\ManagedVpnOnline::class)->dispatch())
            ->everyFiveSeconds()->name('managed-vpn:online')->withoutOverlapping();
        $schedule->call(function () {
            if (\Illuminate\Support\Facades\Schema::hasTable('speedbox_openvpn_sessions')) {
                \Illuminate\Support\Facades\DB::table('speedbox_openvpn_sessions')
                    ->where(fn ($q) => $q->where('durable', false)->orWhereNotNull('closed_at'))
                    ->where('expires_at','<',time()-30*86400)->delete();
            }
        })->daily()->name('openvpn:prune-sessions')->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\PanelWalletLowBalanceRunner::class)->tick())
            ->everyMinute()->name('panel-wallet:low-balance-warning')->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\SubscriptionReservationService::class)->tick())
            ->everyMinute()->name('subscription-reservation-activation')->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\ReservationNotificationRunner::class)->tick())
            ->everyMinute()->name('subscription-reservation-notifications')->withoutOverlapping();

        $schedule->call(fn () => app(\App\Services\TunnelOutageMonitor::class)->tick())
            ->everyMinute()->name('tunnels:outage-monitor')->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\ConnectionAdmission::class)->pruneExpired())
            ->everyMinute()->name('connections:expired-leases')->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\SubscriptionTrafficReset::class)->tick())
            ->everyMinute()->name('subscription:traffic-reset')->withoutOverlapping();
        // هر دقیقه اعلان‌هایی که موعدشان رسیده را چک و ارسال کن
        $schedule->call(function () {
            app(AnnouncementDueRunner::class)->tick();
        })
        ->everyMinute()
        ->name('announcements:due-tick')
        ->evenInMaintenanceMode();

        // ←← جاب جدید: ست‌کردن expired_at برای v2_user وقتی t مقدار گرفت
        $schedule->call(function () {
            app(V2UserExpiryRunner::class)->tick();
        })
        ->everyMinute()                 // هم‌راستا با بالا؛ throttle داخل سرویس فعال است
        ->name('v2user:expiry-tick')
        ->evenInMaintenanceMode();
        // ->onOneServer();  // اگر چند سرور داری و cache/lock توزیع‌شده داری، می‌تونی این را هم اضافه کنی

        $schedule->call(function () {
            app(BotPaymentMessageCleanupRunner::class)->tick();
        })
        ->everyMinute()
        ->name('bot-payment-message-cleanup')
        ->evenInMaintenanceMode();

        $schedule->call(function () {
            app(
                UserBotCardProcessingRecoveryRunner::class
            )->tick();
        })
        ->everyMinute()
        ->name('userbot-card-processing-recovery')
        ->withoutOverlapping()
        ->evenInMaintenanceMode();

        $schedule->call(function () {
            app(
                UserBotTelegramDeliveryRetryRunner::class
            )->tick();
        })
        ->everyMinute()
        ->name(
            'userbot-telegram-delivery-retry'
        )
        ->withoutOverlapping()
        ->evenInMaintenanceMode();

        $schedule->call(function () {
            app(
                UserBotExpiryWarningRunner::class
            )->tick();
        })
        ->everyFiveMinutes()
        ->name('userbot-expiry-warning')
        ->withoutOverlapping()
        ->evenInMaintenanceMode();

        $schedule->call(fn () => app(UserBotTrafficWarningRunner::class)->tick())
            ->everyFiveMinutes()->name('userbot-traffic-warning')
            ->withoutOverlapping()->evenInMaintenanceMode();

        $schedule->call(function () {
            app(
                UserBotSmsEventCleanupRunner::class
            )->tick();
        })
        ->dailyAt('03:20')
        ->name(
            'userbot-sms-event-cleanup'
        )
        ->withoutOverlapping()
        ->evenInMaintenanceMode();

        $schedule->command('crypto:verify-topups')->everyFiveMinutes()->withoutOverlapping();

        $schedule->command('userbot:verify-crypto-orders')->everyFiveMinutes()->withoutOverlapping();
        $schedule->command('userbot:sync-public-usernames')->everyThirtyMinutes()->withoutOverlapping()->runInBackground();
        $schedule->command('telegram:broadcast-work')
            ->everyTenSeconds()->when($this->ifWorkDue(fn () => app(BroadcastWorker::class)->hasDueCampaigns()))
            ->runInBackground();
        $schedule->command('telegram:broadcast-work --prune')->dailyAt('03:40')->runInBackground();

        $schedule->call(function () {
            app(ReceiptAiAutoApproveRunner::class)->tick();
        })
        ->everyMinute()
        ->name('receipt-ai-auto-approve')
        ->withoutOverlapping()
        ->evenInMaintenanceMode();

    }

    // Check on every scheduled occurrence. On an inconclusive check, let the
    // original command run and perform its own validation and locking.
    private function ifWorkDue(\Closure $check): \Closure
    {
        return static function () use ($check): bool {
            try {
                return $check();
            } catch (\Throwable) {
                return true;
            }
        };
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');
        require base_path('routes/console.php');
    }
}



