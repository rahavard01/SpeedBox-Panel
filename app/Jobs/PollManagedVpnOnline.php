<?php

namespace App\Jobs;

use App\Services\ManagedVpnOnline;
use Illuminate\Contracts\Queue\{ShouldBeUnique, ShouldQueue};
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class PollManagedVpnOnline implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $timeout = 25;
    public int $tries = 1;
    public int $uniqueFor = 60;

    public function __construct(public readonly string $service, public readonly int $instanceId) {}

    public function uniqueId(): string
    {
        return $this->service.':'.$this->instanceId;
    }

    public function handle(ManagedVpnOnline $online): void
    {
        try {
            $online->refresh($this->service, $this->instanceId);
        } catch (Throwable $error) {
            // The scheduler retries automatically. Avoid recording a failed job on every poll.
            if (Cache::add('managed-vpn:online-error:'.$this->uniqueId(), true, 300)) report($error);
        }
    }
}
