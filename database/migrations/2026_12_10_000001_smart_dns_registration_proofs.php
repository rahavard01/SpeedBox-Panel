<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const TABLES = ['speedbox_smart_dns_accounts', 'speedbox_smart_dns_ingress_accounts'];

    public function up(): void
    {
        Schema::table('speedbox_smart_dns_instances', fn (Blueprint $table) => $table->char('proof_epoch', 32)->nullable());
        Schema::table('speedbox_smart_dns_instances', function (Blueprint $table) {
            $table->unsignedBigInteger('lease_attempt_at')->nullable();
            $table->unsignedBigInteger('lease_ack_at')->nullable();
            $table->unsignedBigInteger('lease_deadline')->nullable();
            $table->string('lease_error', 60)->nullable();
        });
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('registration_method', 16)->default('legacy');
                $table->unsignedBigInteger('verified_at')->nullable();
                $table->unsignedBigInteger('proof_expires')->nullable();
                $table->char('verified_endpoint', 64)->nullable();
                $table->char('grant_generation', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('speedbox_smart_dns_instances', fn (Blueprint $table) => $table->dropColumn(['proof_epoch', 'lease_attempt_at', 'lease_ack_at', 'lease_deadline', 'lease_error']));
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn([
                'registration_method', 'verified_at', 'proof_expires', 'verified_endpoint', 'grant_generation',
            ]));
        }
    }
};
