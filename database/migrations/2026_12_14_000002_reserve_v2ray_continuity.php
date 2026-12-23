<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('speedbox_connection_leases', function (Blueprint $table) {
            $table->unsignedBigInteger('reserved_until')->default(0);
            $table->unsignedBigInteger('predecessor_until')->default(0);
            $table->unsignedBigInteger('reserved_bytes')->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('speedbox_connection_leases')->where('reserved_until', '>', time())->exists()) {
            throw new RuntimeException('Active V2Ray reservations must drain before rollback.');
        }
        Schema::table('speedbox_connection_leases', fn (Blueprint $t) => $t->dropColumn(['reserved_until', 'reserved_bytes', 'predecessor_until']));
    }
};
