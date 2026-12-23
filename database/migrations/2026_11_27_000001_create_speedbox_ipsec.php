<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('speedbox_ipsec_instances')) {
            Schema::create('speedbox_ipsec_instances', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('managed_server_id')->unique();
                $table->unsignedBigInteger('tunnel_id')->nullable()->index();
                $table->string('owner_id', 32)->unique();
                $table->string('name', 100);
                $table->string('endpoint_host', 253);
                $table->string('listen_ip', 15);
                $table->json('protocols');
                $table->json('dns');
                $table->string('ike_network', 18)->nullable();
                $table->string('l2tp_network', 18)->nullable();
                $table->text('psk')->nullable();
                $table->text('radius_secret');
                $table->boolean('enabled')->default(true);
                $table->string('status', 24)->default('queued');
                $table->text('last_error')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('speedbox_ipsec_accounts')) {
            Schema::create('speedbox_ipsec_accounts', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->primary();
                $table->unsignedBigInteger('instance_id')->index();
                $table->text('password');
                $table->unsignedBigInteger('uploaded')->default(0);
                $table->unsignedBigInteger('downloaded')->default(0);
                $table->unsignedInteger('online')->default(0);
                $table->timestamps();
            });
        }
        foreach (['v2_user', 'v2_plan'] as $table) {
            if (!Schema::hasColumn($table, 'ipsec_instance_id')) {
                Schema::table($table, fn (Blueprint $schema) => $schema->unsignedBigInteger('ipsec_instance_id')->nullable()->index());
            }
        }
    }

    public function down(): void
    {
        if (DB::table('speedbox_ipsec_instances')->exists() || DB::table('v2_user')->whereIn('service_type', ['ikev2', 'l2tp'])->exists()) {
            throw new RuntimeException('ابتدا سرویس‌ها و حساب‌های IPsec را از پنل خارج کنید.');
        }
        foreach (['v2_user', 'v2_plan'] as $table) {
            Schema::table($table, function (Blueprint $schema) {
                $schema->dropIndex(['ipsec_instance_id']);
                $schema->dropColumn('ipsec_instance_id');
            });
        }
        Schema::dropIfExists('speedbox_ipsec_accounts');
        Schema::dropIfExists('speedbox_ipsec_instances');
    }
};
