<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('store_orders', function (Blueprint $table) {
            // Null includes legacy orders. It is never permission to credit a reseller.
            $table->string('supply_state', 20)->nullable()->index();
            $table->timestamp('supply_request_at')->nullable();
            $table->timestamp('supply_decision_at')->nullable();
            $table->unsignedBigInteger('supply_decided_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('store_orders', function (Blueprint $table) {
            $table->dropIndex(['supply_state']);
            $table->dropColumn(['supply_state','supply_request_at','supply_decision_at','supply_decided_by']);
        });
    }
};
