<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const TABLES = ['speedbox_ipsec_instances', 'speedbox_smart_dns_instances'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (!Schema::hasColumn($table, 'certificate_config')) {
                Schema::table($table, fn (Blueprint $schema) => $schema->longText('certificate_config')->nullable());
            }
        }
        if (!Schema::hasColumn('speedbox_ipsec_instances', 'route_mode')) {
            Schema::table('speedbox_ipsec_instances', fn (Blueprint $schema) => $schema->string('route_mode', 12)->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('speedbox_ipsec_instances', fn (Blueprint $schema) => $schema->dropColumn('route_mode'));
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $schema) => $schema->dropColumn('certificate_config'));
        }
    }
};
