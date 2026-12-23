<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    private const CERTIFICATES = ['speedbox_anyconnect_instances', 'speedbox_ipsec_instances', 'speedbox_smart_dns_instances'];

    public function up(): void
    {
        foreach (self::CERTIFICATES as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->longText('recovery_certificate')->nullable());
        }
        Schema::table('speedbox_wireguard_instances', fn (Blueprint $table) => $table->text('recovery_key')->nullable());
        DB::transaction(function () {
            foreach (['v2_user', 'v2_plan', 'panel_tariff_groups'] as $table) {
                DB::table($table)->where('service_type', 'l2tp')->update(['service_type' => 'ikev2']);
            }
        });
        if (Schema::hasTable('failed_jobs') && !Schema::hasColumn('failed_jobs', 'uuid')) {
            Schema::table('failed_jobs', fn (Blueprint $table) => $table->string('uuid')->nullable()->unique());
            DB::table('failed_jobs')->whereNull('uuid')->select('id')->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('failed_jobs')->where('id', $row->id)->update(['uuid' => (string) Str::uuid()]);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::CERTIFICATES as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('recovery_certificate'));
        }
        Schema::table('speedbox_wireguard_instances', fn (Blueprint $table) => $table->dropColumn('recovery_key'));
    }
};
