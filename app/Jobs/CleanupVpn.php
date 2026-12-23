<?php

namespace App\Jobs;

use App\Services\VpnCleanup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class CleanupVpn implements ShouldQueue
{
    use Queueable;

    public int $timeout = 400;
    public int $tries = 1;

    public function __construct(public readonly int $id) {}

    public function handle(): void
    {
        VpnCleanup::retry($this->id);
    }
}
