<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('store_models', function (Blueprint $t) {
            $t->unsignedInteger('fx_rate')->nullable();
            $t->unsignedInteger('fx_cost')->nullable();
        });
        Schema::table('store_prices', function (Blueprint $t) {
            $t->unsignedInteger('basis_cost')->nullable();
            $t->unsignedInteger('basis_price')->nullable();
        });
        Schema::create('store_exchange_rates', function (Blueprint $t) {
            $t->string('asset', 12)->primary();
            $t->unsignedInteger('rate')->nullable();
            $t->unsignedInteger('candidate')->nullable();
            $t->unsignedBigInteger('attempted_at')->default(0);
            $t->unsignedBigInteger('accepted_at')->nullable();
        });
        DB::table('store_exchange_rates')->insert(['asset'=>'usdt']);
    }

    public function down(): void
    {
        Schema::dropIfExists('store_exchange_rates');
        Schema::table('store_prices', fn (Blueprint $t) => $t->dropColumn(['basis_cost','basis_price']));
        Schema::table('store_models', fn (Blueprint $t) => $t->dropColumn(['fx_rate','fx_cost']));
    }
};
