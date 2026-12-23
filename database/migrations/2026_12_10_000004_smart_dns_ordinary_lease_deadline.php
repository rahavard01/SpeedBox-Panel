<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('speedbox_smart_dns_instances', fn (Blueprint $table) =>
            $table->unsignedBigInteger('ordinary_lease_deadline')->nullable());
    }

    public function down(): void
    {
        Schema::table('speedbox_smart_dns_instances', fn (Blueprint $table) =>
            $table->dropColumn('ordinary_lease_deadline'));
    }
};
