<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('speedbox_vpn_cleanup')) return;
        // Independent of the retired service and its operation history.
        Schema::create('speedbox_vpn_cleanup', function (Blueprint $table) {
            $table->id();
            $table->text('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedBigInteger('due_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('speedbox_vpn_cleanup') && DB::table('speedbox_vpn_cleanup')->exists()) {
            throw new RuntimeException('Pending VPN cleanup must finish before rollback.');
        }
        Schema::dropIfExists('speedbox_vpn_cleanup');
    }
};
