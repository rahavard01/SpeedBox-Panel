<?php

namespace App\Jobs;

use App\Models\{SmartDnsInstance, VpnOperation};
use App\Services\SmartDnsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class SyncSmartDns implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1100;
    public int $tries = 4;

    public function __construct(public readonly int $id)
    {
    }

    public function handle(SmartDnsService $service): void
    {
        if (!$service->synchronize($this->id)) $this->release(12);
    }

    public function failed(Throwable $error): void
    {
        $message = 'عملیات Smart DNS در صف متوقف شد.';
        $deleting = SmartDnsInstance::whereKey($this->id)->where('status', 'deleting');
        if ($deleting->exists()) {
            $deleting->update(['last_error' => $message]);
            return;
        }
        VpnOperation::failUnfinished('smartdns', $this->id, '*', $message);
        SmartDnsInstance::whereKey($this->id)->where('status', 'queued')
            ->update(['status' => 'failed', 'last_error' => $message]);
    }
}
