<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('speedbox_openvpn_instances')) {
            Schema::create('speedbox_openvpn_instances', function (Blueprint $table) {
                $table->id();
                $table->uuid('owner_id')->unique();
                $table->string('name', 100);
                $table->string('endpoint_host', 253)->unique();
                $table->string('backup_host', 253)->nullable();
                $table->unsignedSmallInteger('port');
                $table->string('protocol', 3);
                $table->json('dns');
                $table->boolean('enabled')->default(false);
                $table->string('status', 24)->default('stopped');
                $table->longText('pki');
                $table->text('last_error')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('speedbox_openvpn_nodes')) {
            Schema::create('speedbox_openvpn_nodes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('instance_id')->index();
                $table->unsignedBigInteger('managed_server_id')->index();
                $table->unsignedBigInteger('ingress_server_id')->nullable()->index();
                $table->string('network', 18)->unique();
                $table->string('link_network', 18)->nullable()->unique();
                $table->unsignedSmallInteger('link_port')->nullable();
                $table->boolean('desired')->default(true);
                $table->longText('material');
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('speedbox_openvpn_profiles')) {
            Schema::create('speedbox_openvpn_profiles', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('instance_id')->index();
                $table->unsignedBigInteger('user_id');
                $table->unsignedTinyInteger('device');
                $table->uuid('identity')->unique();
                $table->longText('material');
                $table->unique(['user_id', 'device'], 'sb_ovpn_profile_device');
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('speedbox_openvpn_sessions')) {
            Schema::create('speedbox_openvpn_sessions', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('node_id')->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->uuid('identity')->index();
                $table->unsignedBigInteger('uploaded')->default(0);
                $table->unsignedBigInteger('downloaded')->default(0);
                $table->unsignedInteger('expires_at')->index();
                $table->unsignedInteger('closed_at')->nullable()->index();
            });
        }
        foreach (['v2_plan', 'v2_user'] as $name) {
            if (!Schema::hasColumn($name, 'openvpn_instance_id')) {
                Schema::table($name, fn (Blueprint $table) => $table->unsignedBigInteger('openvpn_instance_id')->nullable()->index());
            }
        }
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('v2_user')->where('service_type', 'openvpn')->exists()
            || \Illuminate\Support\Facades\DB::table('speedbox_openvpn_instances')->exists()) {
            throw new RuntimeException('سرویس‌ها و حساب‌های OpenVPN باید ابتدا از پنل خارج شوند.');
        }
        foreach (['v2_user', 'v2_plan'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['openvpn_instance_id']);
                $table->dropColumn('openvpn_instance_id');
            });
        }
        foreach (['sessions', 'profiles', 'nodes', 'instances'] as $name) {
            Schema::dropIfExists('speedbox_openvpn_'.$name);
        }
    }
};
