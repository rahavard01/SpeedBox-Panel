<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('speedbox_wireguard_peers', function (Blueprint $table): void {
            $table->unsignedBigInteger('last_activity_at')->default(0);
            $table->index(['instance_id', 'last_activity_at'], 'sb_wg_peer_activity_index');
        });
    }

    public function down(): void
    {
        Schema::table('speedbox_wireguard_peers', function (Blueprint $table): void {
            $table->dropIndex('sb_wg_peer_activity_index');
            $table->dropColumn('last_activity_at');
        });
    }
};
