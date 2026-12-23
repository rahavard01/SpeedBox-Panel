<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('speedbox_smart_dns_lab_sessions', function (Blueprint $table) {
            $table->string('id', 32)->primary();
            $table->unsignedBigInteger('service_id');
            $table->unsignedBigInteger('host_id')->index();
            $table->unsignedBigInteger('subject');
            $table->json('configuration');
            $table->unsignedBigInteger('ends_at')->index();
        });
        Schema::create('speedbox_smart_dns_trials', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('service_id')->index();
            $table->string('session_id', 32);
            $table->string('fingerprint', 64)->unique();
            $table->json('observation');
            $table->unsignedBigInteger('recorded_at')->index();
        });
        Schema::create('speedbox_smart_dns_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('service_id')->index();
            $table->string('status', 16)->index();
            $table->json('specification');
            $table->timestamps();
        });
        Schema::create('speedbox_smart_dns_rule_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedBigInteger('rollback_of')->nullable();
            $table->json('rules');
            $table->unsignedBigInteger('published_at');
        });
        Schema::create('speedbox_smart_dns_rule_head', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('version_id')->nullable();
        });
        DB::table('speedbox_smart_dns_rule_head')->insert(['id' => 1, 'version_id' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('speedbox_smart_dns_rule_head');
        Schema::dropIfExists('speedbox_smart_dns_rule_versions');
        Schema::dropIfExists('speedbox_smart_dns_rules');
        Schema::dropIfExists('speedbox_smart_dns_trials');
        Schema::dropIfExists('speedbox_smart_dns_lab_sessions');
    }
};
