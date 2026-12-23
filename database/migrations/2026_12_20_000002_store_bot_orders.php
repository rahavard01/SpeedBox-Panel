<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('store_prices', function (Blueprint $table) {
            $table->unsignedBigInteger('price')->default(0);
        });
        Schema::table('store_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('bot_order_id')->nullable()->unique();
            $table->unsignedBigInteger('sale_amount')->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->string('order_code', 80)->nullable();
        });

        // Old prices use a different currency and must never become toman quotes.
        DB::table('store_prices')->update(['enabled'=>false]);
        DB::table('store_channels')->update(['enabled'=>false]);
    }

    public function down(): void
    {
        if (DB::table('store_orders')->whereNotNull('bot_order_id')->exists()) {
            throw new RuntimeException('Store payment records must be preserved.');
        }
        DB::table('store_prices')->update(['enabled'=>false]);
        DB::table('store_channels')->update(['enabled'=>false]);
        Schema::table('store_orders', function (Blueprint $table) {
            $table->dropUnique(['bot_order_id']);
            $table->dropColumn(['bot_order_id','sale_amount','payment_method','order_code']);
        });
        Schema::table('store_prices', fn (Blueprint $table) => $table->dropColumn('price'));
    }
};
