<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('store_products', function (Blueprint $t) {
            $t->unsignedInteger('capacity')->nullable();
        });
        Schema::table('store_orders', function (Blueprint $t) {
            $t->boolean('capacity_reserved')->default(false);
            $t->unsignedBigInteger('ticket_id')->nullable()->unique();
            $t->unsignedBigInteger('delivered_by')->nullable();
            $t->string('delivery_actor', 100)->nullable();
            $t->timestamp('notice_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->index(['kind','state','owner_id'],'store_delivery_queue');
        });
    }

    public function down(): void
    {
        Schema::table('store_orders', function (Blueprint $t) {
            $t->dropIndex('store_delivery_queue');
            $t->dropUnique(['ticket_id']);
            $t->dropColumn(['capacity_reserved','ticket_id','delivered_by','delivery_actor','notice_at','ended_at']);
        });
        Schema::table('store_products', fn(Blueprint $t) => $t->dropColumn('capacity'));
    }
};
