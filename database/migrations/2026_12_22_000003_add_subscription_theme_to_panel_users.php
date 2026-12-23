<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('panel_users', function (Blueprint $table) {
            $table->string('subscription_theme', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('panel_users', function (Blueprint $table) {
            $table->dropColumn('subscription_theme');
        });
    }
};
