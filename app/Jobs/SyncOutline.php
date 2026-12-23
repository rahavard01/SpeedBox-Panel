<?php

namespace App\Jobs;

use App\Models\{OutlineInstance, VpnOperation};
use App\Services\OutlineService;
use Illuminate\Contracts\Queue\{ShouldQueue, ShouldBeUniqueUntilProcessing};
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class SyncOutline implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Queueable;

    // A burst of account edits needs only one pending sync. Release at start so
    // a change during an SSH call can still schedule one follow-up.
    public int $uniqueFor = 600;

    public function uniqueId(): string
    {
        return (string) $this->id;
    }

    public int $timeout = 190;
    public int $tries = 4;

    public function __construct(public readonly int $id)
    {
    }

    public function handle(OutlineService $service): void
    {
        if (!$service->synchronize($this->id)) $this->release(12);
    }

    public function failed(Throwable $error): void
    {
        $message = 'عملیات Outline در صف متوقف شد.';
        VpnOperation::failUnfinished('outline', $this->id, '*', $message);
        foreach (['queued'=>'failed', 'stopping'=>'stop_failed', 'deleting'=>'delete_failed'] as $old => $next) {
            OutlineInstance::whereKey($this->id)->where('status', $old)->update(['status'=>$next, 'last_error'=>$message]);
        }
    }
}
