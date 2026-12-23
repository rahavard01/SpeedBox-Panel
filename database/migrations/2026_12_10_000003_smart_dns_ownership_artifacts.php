<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('speedbox_smart_dns_ownership_artifacts', function (Blueprint $table) {
            $table->char('digest', 64)->primary();
            $table->string('domain', 180);
            $table->string('source', 512);
            $table->text('body');
            $table->unsignedBigInteger('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('speedbox_smart_dns_ownership_artifacts');
    }
};
