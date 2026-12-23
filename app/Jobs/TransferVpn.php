<?php

namespace App\Jobs;

use App\Services\VpnTransferService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class TransferVpn implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1300;
    public int $tries = 3;
    public int $backoff = 30;

    public function __construct(public readonly int $operationId)
    {
    }

    public function handle(VpnTransferService $service): void
    {
        if (!$service->execute($this->operationId)) {
            $this->release(45);
        }
    }

    public function failed(): void
    {
        app(VpnTransferService::class)->markInterrupted($this->operationId);
    }
}
