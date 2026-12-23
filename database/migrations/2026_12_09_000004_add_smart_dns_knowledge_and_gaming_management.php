<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('speedbox_smart_dns_knowledge_versions', function (Blueprint $table) {
            $table->string('digest', 64)->primary();
            $table->string('parent', 64)->nullable();
            $table->json('records');
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('reviewed_at')->nullable();
        });
        Schema::create('speedbox_smart_dns_knowledge_head', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('digest', 64)->nullable();
        });
        DB::table('speedbox_smart_dns_knowledge_head')->insert(['id' => 1, 'digest' => null]);
        Schema::create('speedbox_smart_dns_discovery_candidates', function (Blueprint $table) {
            $table->string('domain', 180)->primary();
            $table->unsignedBigInteger('first_seen_at');
            $table->unsignedBigInteger('last_seen_at')->index();
            $table->json('indicators');
        });
        Schema::table('speedbox_smart_dns_gaming_control', function (Blueprint $table) {
            $table->boolean('enabled')->nullable();
            $table->json('limits')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('speedbox_smart_dns_gaming_control', fn (Blueprint $table) => $table->dropColumn(['enabled', 'limits']));
        Schema::dropIfExists('speedbox_smart_dns_discovery_candidates');
        Schema::dropIfExists('speedbox_smart_dns_knowledge_head');
        Schema::dropIfExists('speedbox_smart_dns_knowledge_versions');
    }
};
