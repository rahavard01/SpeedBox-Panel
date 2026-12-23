<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;

final class RefreshSmartDnsKnowledge implements ShouldQueue
{
    use Queueable;

    public int $timeout = 135;

    public function handle(): void
    {
        if (Artisan::call('smartdns:refresh-knowledge') !== 0) throw new \RuntimeException('smartdns_knowledge_refresh_failed');
    }
}
