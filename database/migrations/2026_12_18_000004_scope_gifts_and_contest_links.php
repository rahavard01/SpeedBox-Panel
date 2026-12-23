<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('growth_contest_links')) {
            Schema::create('growth_contest_links', function (Blueprint $table) {
                $table->unsignedBigInteger('campaign_id');
                $table->unsignedBigInteger('sender');
                $table->unsignedBigInteger('account_id');
                $table->primary(['campaign_id', 'sender']);
            });
        }

        // Build the narrower constraint first, keeping existing recipient hashes intact.
        if (! Schema::hasIndex('growth_gifts', 'gift_recipient_per_bot')) {
            Schema::table('growth_gifts', fn (Blueprint $table) => $table->unique(['setting_id', 'recipient_key'], 'gift_recipient_per_bot'));
        }
        if (Schema::hasIndex('growth_gifts', 'growth_gifts_recipient_key_unique')) {
            Schema::table('growth_gifts', fn (Blueprint $table) => $table->dropUnique(['recipient_key']));
        }
    }

    public function down(): void
    {
        if (DB::table('growth_gifts')->whereNotNull('recipient_key')->groupBy('recipient_key')->havingRaw('count(*) > 1')->exists()) {
            throw new RuntimeException('Cannot restore global gift uniqueness without losing per-bot history.');
        }
        Schema::table('growth_gifts', fn (Blueprint $table) => $table->unique('recipient_key'));
        Schema::table('growth_gifts', fn (Blueprint $table) => $table->dropUnique('gift_recipient_per_bot'));
        Schema::dropIfExists('growth_contest_links');
    }
};
