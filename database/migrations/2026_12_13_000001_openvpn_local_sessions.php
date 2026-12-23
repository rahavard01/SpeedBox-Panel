<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    private const TABLE = 'speedbox_openvpn_sessions';

    public function up(): void
    {
        if (!Schema::hasColumn(self::TABLE, 'durable')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->boolean('durable')->default(false);
                $table->unsignedTinyInteger('device')->nullable();
                $table->unsignedBigInteger('generation')->nullable();
                $table->unsignedBigInteger('ceiling')->default(0);
                $table->unsignedBigInteger('serial')->default(0);
                $table->index(['user_id', 'closed_at'], 'ovpn_account_open');
            });
        }
        // Tag live pre-upgrade sessions before the next billing cycle.
        DB::table(self::TABLE)->whereNull('closed_at')->whereNull('generation')
            ->where('expires_at', '>', time())->update([
                'generation' => DB::raw('(select COALESCE(subscription_generation,0) + COALESCE(reset_count,0) from v2_user where v2_user.id = speedbox_openvpn_sessions.user_id)'),
                'device' => DB::raw('(select device from speedbox_openvpn_profiles where speedbox_openvpn_profiles.identity = speedbox_openvpn_sessions.identity)'),
            ]);
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->where('durable', true)->whereNull('closed_at')->exists()) {
            throw new RuntimeException('Stop and reconcile all OpenVPN hosts before rollback.');
        }
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropIndex('ovpn_account_open');
            $table->dropColumn(['durable', 'device', 'generation', 'ceiling', 'serial']);
        });
    }
};
