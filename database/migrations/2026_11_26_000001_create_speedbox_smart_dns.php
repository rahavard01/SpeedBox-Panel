<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('speedbox_smart_dns_instances')) {
            Schema::create('speedbox_smart_dns_instances', function (Blueprint $table) {
                $table->id();
                $table->uuid('owner_id')->unique();
                $table->unsignedBigInteger('managed_server_id')->unique();
                $table->string('name', 100);
                $table->string('dns_primary', 45);
                $table->string('dns_secondary', 45)->nullable();
                $table->string('doh_host', 253)->nullable();
                $table->unsignedSmallInteger('doh_port')->default(443);
                $table->text('configuration');
                $table->boolean('enabled')->default(true);
                $table->string('status', 24)->default('queued');
                $table->text('last_error')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('speedbox_smart_dns_accounts')) {
            Schema::create('speedbox_smart_dns_accounts', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->primary();
                $table->unsignedBigInteger('instance_id')->index();
                $table->string('source_ip', 45)->nullable();
                $table->timestamps();
                $table->unique(['instance_id', 'source_ip']);
            });
        }
        foreach (['v2_plan', 'v2_user'] as $table) {
            if (!Schema::hasColumn($table, 'smart_dns_instance_id')) {
                Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('smart_dns_instance_id')->nullable()->index());
            }
        }
    }

    public function down(): void
    {
        if (DB::table('speedbox_smart_dns_instances')->exists() || DB::table('v2_user')->where('service_type', 'smartdns')->exists()) {
            throw new RuntimeException('ابتدا سرویس‌ها و حساب‌های Smart DNS را از پنل خارج کنید.');
        }
        foreach (['v2_user', 'v2_plan'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex(['smart_dns_instance_id']);
                $t->dropColumn('smart_dns_instance_id');
            });
        }
        Schema::dropIfExists('speedbox_smart_dns_accounts');
        Schema::dropIfExists('speedbox_smart_dns_instances');
    }
};
