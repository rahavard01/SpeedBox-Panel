<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::table('speedbox_smart_dns_instances', function (Blueprint $table) {
            $table->unsignedBigInteger('ingress_instance_id')->nullable()->unique();
        });

        Schema::create('speedbox_smart_dns_ingress_accounts', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();
            $table->unsignedBigInteger('instance_id')->index();
            $table->string('source_ip', 45);
            $table->timestamps();
            $table->unique(['instance_id', 'source_ip']);
        });
    }

    public function down(): void
    {
        if (DB::table('speedbox_smart_dns_ingress_accounts')->exists()
            || DB::table('speedbox_smart_dns_instances')->whereNotNull('ingress_instance_id')->exists()) {
            throw new RuntimeException('Remove Smart DNS ingress links before rolling back.');
        }
        Schema::dropIfExists('speedbox_smart_dns_ingress_accounts');
        Schema::table('speedbox_smart_dns_instances', function (Blueprint $table) {
            $table->dropUnique(['ingress_instance_id']);
            $table->dropColumn('ingress_instance_id');
        });
    }
};
