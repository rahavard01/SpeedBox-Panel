<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('speedbox_outline_instances')) {
            Schema::create('speedbox_outline_instances', function (Blueprint $table) {
                $table->id();
                $table->string('owner_id', 32)->unique();
                $table->unsignedBigInteger('managed_server_id');
                $table->string('name', 100);
                $table->string('endpoint_host', 253);
                $table->unsignedSmallInteger('port');
                $table->boolean('enabled')->default(true);
                $table->string('status', 24)->default('queued');
                $table->text('last_error')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();
                $table->unique(['managed_server_id', 'port']);
            });
        }
        if (!Schema::hasTable('speedbox_outline_profiles')) {
            Schema::create('speedbox_outline_profiles', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('instance_id')->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedSmallInteger('device');
                $table->string('identity', 32)->unique();
                $table->text('secret');
                $table->unsignedBigInteger('uploaded')->default(0);
                $table->unsignedBigInteger('downloaded')->default(0);
                $table->unsignedBigInteger('last_seen_at')->default(0);
                $table->timestamps();
                $table->unique(['user_id', 'device']);
            });
        }
        foreach (['v2_user', 'v2_plan'] as $name) {
            if (!Schema::hasColumn($name, 'outline_instance_id')) {
                Schema::table($name, fn (Blueprint $table) => $table->unsignedBigInteger('outline_instance_id')->nullable()->index());
            }
        }
    }

    public function down(): void
    {
        if (DB::table('speedbox_outline_instances')->exists() || DB::table('v2_user')->where('service_type', 'outline')->exists()) {
            throw new RuntimeException('ابتدا سرویس‌ها و حساب‌های Outline را از پنل خارج کنید.');
        }
        foreach (['v2_user', 'v2_plan'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['outline_instance_id']);
                $table->dropColumn('outline_instance_id');
            });
        }
        Schema::dropIfExists('speedbox_outline_profiles');
        Schema::dropIfExists('speedbox_outline_instances');
    }
};
