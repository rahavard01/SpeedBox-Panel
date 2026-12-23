<?php

namespace App\Jobs;

use App\Services\SmartDnsService;
use Illuminate\Contracts\Queue\{ShouldBeUniqueUntilProcessing, ShouldQueue};
use Illuminate\Foundation\Queue\Queueable;

/** Only scheduler ticks coalesce. Commands and lifecycle operations still use SyncSmartDns. */
final class PeriodicSmartDnsSync implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public int $uniqueFor = 1200;
    public int $timeout = 1100;
    public int $tries = 1;

    public function __construct(public readonly int $id, public readonly int $queuedAt)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->id;
    }

    public function handle(SmartDnsService $service): void
    {
        $start = time();
        // synchronize() acquires the same service lock and reads the current state.
        // On contention the next minute's tick is the retry, never a second backlog.
        $applied = $service->synchronize($this->id);
        if (!$applied || $start - $this->queuedAt >= 60 || time() - $start >= 60) {
            logger()->notice('Smart DNS periodic sync delayed.', ['instance_id' => $this->id,
                'wait_s' => $start - $this->queuedAt, 'elapsed_s' => time() - $start, 'busy' => !$applied]);
        }
    }
}
