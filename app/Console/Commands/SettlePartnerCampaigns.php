<?php

namespace App\Console\Commands;

use App\Services\Growth\PartnerCampaigns;
use Illuminate\Console\Command;

final class SettlePartnerCampaigns extends Command
{
    protected $signature = 'growth:partners';

    protected $description = 'Reconcile partner rewards and release unused referral budgets';

    public function handle(): int
    {
        PartnerCampaigns::reconcile();

        return self::SUCCESS;
    }
}
