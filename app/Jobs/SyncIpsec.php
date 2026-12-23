<?php

namespace App\Jobs;

use App\Services\IpsecService;
use App\Models\{IpsecInstance, VpnOperation};
use Illuminate\Contracts\Queue\{ShouldQueue, ShouldBeUniqueUntilProcessing};
use Illuminate\Foundation\Queue\Queueable;

final class SyncIpsec implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Queueable;

    // Collapse bursts while queued. Release before execution so edits arriving
    // during an SSH call can schedule one follow-up with the latest settings.
    public int $uniqueFor = 1200;

    public function uniqueId(): string
    {
        return (string) $this->id;
    }

    public int $timeout = 1100;
    public int $tries = 4;

    public function __construct(public readonly int $id)
    {
    }

    public function handle(IpsecService $service): void
    {
        if (!$service->synchronize($this->id)) $this->release(15);
    }

    public function failed(): void
    {
        $message = 'عملیات IPsec در صف متوقف شد.';
        VpnOperation::failUnfinished('ipsec', $this->id, '*', $message);
        foreach (['queued' => 'failed', 'stopping' => 'stop_failed', 'deleting' => 'delete_failed'] as $old => $next) {
            IpsecInstance::whereKey($this->id)->where('status', $old)->update(['status' => $next, 'last_error' => $message]);
        }
    }
}
