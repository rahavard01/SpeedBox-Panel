<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('speedbox_smart_dns_domain_routes', function (Blueprint $table) {
            $table->foreignId('service_id')->constrained('speedbox_smart_dns_instances')->cascadeOnDelete();
            $table->string('domain', 180);
            $table->string('route', 8);
            $table->json('decision');
            $table->unsignedBigInteger('expires_at')->index();
            $table->primary(['service_id', 'domain']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('speedbox_smart_dns_domain_routes');
    }
};
