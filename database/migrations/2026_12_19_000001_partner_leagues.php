<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_campaign_views', function (Blueprint $t) {
            $t->unsignedBigInteger('partner_id');
            $t->unsignedBigInteger('campaign_id');
            $t->dateTime('seen_at');
            $t->primary(['partner_id', 'campaign_id']);
        });
        Schema::create('partner_league_results', function (Blueprint $t) {
            $t->unsignedBigInteger('campaign_id')->primary();
            $t->unsignedBigInteger('admin_id');
            $t->dateTime('paid_at');
            $t->json('standings');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_league_results');
        Schema::dropIfExists('partner_campaign_views');
    }
};
