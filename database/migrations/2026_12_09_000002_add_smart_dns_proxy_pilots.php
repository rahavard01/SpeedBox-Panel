<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('speedbox_smart_dns_rules', function (Blueprint $table) {
            $table->string('recommendation_key', 64)->nullable()->unique('speedbox_dns_recommendation_unique');
        });
        Schema::create('speedbox_smart_dns_proxy_pilots', function (Blueprint $table) {
            $table->unsignedBigInteger('service_id')->primary();
            $table->foreignId('proxy_server_id')->unique();
            $table->string('revision', 32)->unique();
            $table->json('configuration');
            $table->unsignedBigInteger('expires_at')->index();
            $table->boolean('enabled');
            $table->unsignedBigInteger('last_applied_at')->nullable();
            $table->string('state', 40);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('speedbox_smart_dns_proxy_pilots');
        Schema::table('speedbox_smart_dns_rules', function (Blueprint $table) {
            $table->dropUnique('speedbox_dns_recommendation_unique');
            $table->dropColumn('recommendation_key');
        });
    }
};
