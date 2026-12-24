<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('user_bot_orders', function (Blueprint $t) {
            $t->unsignedBigInteger('first_campaign_id')->nullable()->index();
            $t->unsignedBigInteger('first_base_amount')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_bot_orders', function (Blueprint $t) {
            $t->dropIndex(['first_campaign_id']);
            $t->dropColumn(['first_campaign_id', 'first_base_amount']);
        });
    }
};
