<?php

namespace App\Console\Commands;

use App\Services\Store\StorePricing;
use Illuminate\Console\Command;

final class RefreshStorePrices extends Command
{
    protected $signature = 'store:prices';
    protected $description = 'Refresh USDT-linked store prices and bot tariffs';

    public function handle(): int
    {
        StorePricing::tick();
        return self::SUCCESS;
    }
}
