<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $cutover = now()->toDateTimeString();

        DB::transaction(function () use ($cutover) {
            // Keep terms for payments and referrals that predate the change.
            DB::table('partner_campaign_periods')->where('closes', '>', $cutover)->lockForUpdate()
                ->chunkById(100, function ($periods) use ($cutover) {
                    foreach ($periods as $period) {
                        $rules = json_decode($period->rules, true, flags: JSON_THROW_ON_ERROR);
                        if (empty($rules['partners'])) {
                            continue;
                        }

                        $rules['partners'] = [];
                        $updated = json_encode($rules, JSON_THROW_ON_ERROR);
                        if ($period->opens >= $cutover) {
                            DB::table('partner_campaign_periods')->where('id', $period->id)->update(['rules' => $updated]);

                            continue;
                        }

                        DB::table('partner_campaign_periods')->where('id', $period->id)->update(['closes' => $cutover]);
                        DB::table('partner_campaign_periods')->insert([
                            'campaign_id' => $period->campaign_id,
                            'kind' => $period->kind,
                            'opens' => $cutover,
                            'closes' => $period->closes,
                            'rules' => $updated,
                        ]);
                    }
                });

            DB::table('partner_campaigns')->whereNull('deleted_at')->lockForUpdate()->chunkById(100, function ($campaigns) {
                foreach ($campaigns as $campaign) {
                    $rules = json_decode($campaign->rules, true, flags: JSON_THROW_ON_ERROR);
                    if (empty($rules['partners'])) {
                        continue;
                    }

                    $rules['partners'] = [];
                    DB::table('partner_campaigns')->where('id', $campaign->id)->update([
                        'rules' => json_encode($rules, JSON_THROW_ON_ERROR),
                        'revision' => $campaign->revision + 1,
                        'updated_at' => now(),
                    ]);
                }
            });
        }, 3);
    }

    public function down(): void
    {
        // Payments settled after the cutover retain the terms in effect at that time.
    }
};
