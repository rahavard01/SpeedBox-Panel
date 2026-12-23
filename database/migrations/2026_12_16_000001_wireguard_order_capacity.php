<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('user_bot_orders')) return;
        if (!Schema::hasColumn('user_bot_orders','wg_hold_instance')) {
            Schema::table('user_bot_orders', function (Blueprint $t) {
                $t->unsignedBigInteger('wg_hold_instance')->nullable();
                $t->unsignedTinyInteger('wg_hold_slots')->nullable();
                $t->timestamp('wg_hold_until')->nullable();
            });
        }
        if (!Schema::hasIndex('user_bot_orders','sb_order_wg_hold')) {
            Schema::table('user_bot_orders', fn (Blueprint $t) =>
                $t->index(['wg_hold_instance','status','wg_hold_until'], 'sb_order_wg_hold'));
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('user_bot_orders','wg_hold_instance')) return;
        Schema::table('user_bot_orders', function (Blueprint $t) {
            $t->dropIndex('sb_order_wg_hold');
            $t->dropColumn(['wg_hold_instance','wg_hold_slots','wg_hold_until']);
        });
    }
};
