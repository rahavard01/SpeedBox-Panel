<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('growth_contest_participants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('campaign_id');
            $table->unsignedBigInteger('sender');
            $table->unsignedBigInteger('account_id')->nullable();
            $table->unsignedInteger('score')->default(0);
            $table->unsignedInteger('position')->nullable();
            $table->unsignedInteger('pending')->default(0);
            foreach (['progress_due', 'end_due', 'result_due', 'delivery_due'] as $column) {
                $table->unsignedBigInteger($column)->nullable()->index();
            }
            $table->string('last_notice', 40)->nullable();
            $table->unique(['campaign_id', 'sender'], 'contest_person');
            $table->unique(['campaign_id', 'account_id'], 'contest_account');
            $table->index(['sender', 'campaign_id'], 'contest_history');
        });

        // Existing open contests keep their entrants without replaying past progress.
        DB::table('growth_contest_participants')->insertUsing(['campaign_id', 'sender', 'end_due'],
            DB::table('growth_contest_entries as e')->join('growth_campaigns as c', 'c.id', '=', 'e.campaign_id')
                ->whereNull('c.rules->finalized_at')->whereNull('c.rules->removed_at')
                ->select('e.campaign_id', 'e.sender', 'c.ends')->distinct());
    }

    public function down(): void
    {
        Schema::dropIfExists('growth_contest_participants');
    }
};
