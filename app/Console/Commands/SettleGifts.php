<?php

namespace App\Console\Commands;

use App\Services\Growth\GiftSettlement;
use Illuminate\Console\Command;

final class SettleGifts extends Command
{
    protected $signature = 'growth:settle';
    protected $description = 'Reconcile campaign purchases, expire holds and notify eligible inviters';

    public function handle(GiftSettlement $settlement): int
    {
        $settlement->run();
        \App\Services\Growth\ContestBot::notices();
        return self::SUCCESS;
    }
}
