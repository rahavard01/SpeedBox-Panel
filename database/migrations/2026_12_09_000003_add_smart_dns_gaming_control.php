<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('speedbox_smart_dns_gaming_control', function (Blueprint $table) {
            $table->foreignId('service_id')->primary()->constrained('speedbox_smart_dns_instances')->cascadeOnDelete();
            $table->boolean('paused');
            $table->unsignedBigInteger('changed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('speedbox_smart_dns_gaming_control');
    }
};
