<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->unsignedBigInteger('v2ray_last_seen_at')->nullable();
            $table->unsignedBigInteger('v2ray_reset_generation')->nullable();
            $table->unsignedBigInteger('v2ray_legacy_generation')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_user', fn (Blueprint $table) => $table->dropColumn(['v2ray_last_seen_at', 'v2ray_reset_generation', 'v2ray_legacy_generation']));
    }
};
