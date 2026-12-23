<?php

namespace App\Jobs;

use App\Models\{OpenVpnInstance, VpnOperation};
use App\Services\OpenVpnService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class SyncOpenVpn implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1050;
    public int $tries = 1;
    public int $backoff = 40;

    public function __construct(public readonly int $id, public readonly bool $transfer = false)
    {
        if ($transfer) $this->tries = 3;
    }

    public function handle(OpenVpnService $service): void
    {
        if ($this->transfer) {
            $service->transferDestinations($this->id);
            return;
        }
        $service->synchronize($this->id);
    }

    public function failed(Throwable $error): void
    {
        if ($this->transfer && VpnOperation::transferPending('openvpn', $this->id)) {
            app(OpenVpnService::class)->markTransferInterrupted($this->id);
            return;
        }
        VpnOperation::failUnfinished('openvpn', $this->id, '*', 'عملیات OpenVPN در صف متوقف شد.');
        OpenVpnInstance::whereKey($this->id)->whereIn('status', ['queued', 'deleting'])
            ->update(['status' => 'failed', 'last_error' => 'عملیات OpenVPN در صف متوقف شد.']);
    }
}
