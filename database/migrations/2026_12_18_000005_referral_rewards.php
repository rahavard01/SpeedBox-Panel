<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('growth_contest_links', 'reward_snapshot')) {
            Schema::table('growth_contest_links', fn (Blueprint $t) => $t->json('reward_snapshot')->nullable());
        }
        if (! Schema::hasColumn('growth_contest_entries', 'reward_due')) {
            Schema::table('growth_contest_entries', function (Blueprint $t) {
                $t->unsignedBigInteger('joined_at')->nullable();
                $t->unsignedBigInteger('reward_due')->nullable()->index();
            });
        }
        if (! Schema::hasColumn('growth_gifts', 'referral_entry_id')) {
            Schema::table('growth_gifts', function (Blueprint $t) {
                $t->unsignedBigInteger('referral_entry_id')->nullable()->unique();
                $t->timestamp('referral_paid_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('growth_campaigns')->where('rules->mode', 'reward')->exists()) {
            throw new RuntimeException('Rollback would orphan referral rewards.');
        }
        Schema::table('growth_gifts', function (Blueprint $t) {
            $t->dropUnique(['referral_entry_id']);
            $t->dropIndex(['referral_paid_at']);
            $t->dropColumn(['referral_entry_id', 'referral_paid_at']);
        });
        Schema::table('growth_contest_entries', function (Blueprint $t) {
            $t->dropIndex(['reward_due']);
            $t->dropColumn(['joined_at', 'reward_due']);
        });
        Schema::table('growth_contest_links', fn (Blueprint $t) => $t->dropColumn('reward_snapshot'));
    }
};
