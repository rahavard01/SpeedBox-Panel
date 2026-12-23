<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('store_products', 'sale_partners')) {
            Schema::table('store_products', fn(Blueprint $t) => $t->boolean('sale_partners')->nullable());
        }
        if (!Schema::hasTable('store_product_sale_access')) {
            Schema::create('store_product_sale_access', function (Blueprint $t) {
                $t->foreignId('product_id')->constrained('store_products');
                $t->unsignedBigInteger('partner_id');
                $t->primary(['product_id', 'partner_id']);
            });
        }
        DB::transaction(function () {
            DB::table('store_product_sale_access')->insertUsing(['product_id', 'partner_id'],
                DB::table('store_product_access as a')->join('store_products as p', 'p.id', '=', 'a.product_id')
                    ->whereNull('p.sale_partners')->select('a.product_id', 'a.partner_id'));
            DB::table('store_products')->whereNull('sale_partners')->update(['sale_partners' => DB::raw('partners')]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_product_sale_access');
        Schema::table('store_products', fn(Blueprint $t) => $t->dropColumn('sale_partners'));
    }
};
