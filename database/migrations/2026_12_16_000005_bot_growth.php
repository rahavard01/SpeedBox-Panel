<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('growth_campaigns','setting_id')) {
            Schema::table('growth_campaigns', function (Blueprint $t) {
                $t->unsignedBigInteger('setting_id')->nullable()->index();
                $t->unsignedBigInteger('owner_id')->nullable();
            });
        }
        // Shared campaigns have no single owner. Keep reports and all issued links.
        DB::table('growth_campaigns')->whereNull('setting_id')->update(['active'=>false]);
        if (!Schema::hasColumn('growth_gifts','sponsored')) {
            Schema::table('growth_gifts', function (Blueprint $t) {
                $t->unsignedBigInteger('sponsored')->default(0);
                $t->unsignedBigInteger('sponsor_spent')->default(0);
                $t->unsignedBigInteger('dns_days')->default(0);
                $t->char('promotion',64)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('growth_campaigns')->whereNotNull('setting_id')->exists()) {
            throw new RuntimeException('Cannot strip ownership from bot campaigns.');
        }
        Schema::table('growth_gifts',fn(Blueprint $t)=>$t->dropIndex(['promotion']));
        Schema::table('growth_gifts',fn(Blueprint $t)=>$t->dropColumn(['sponsored','sponsor_spent','dns_days','promotion']));
        Schema::table('growth_campaigns',fn(Blueprint $t)=>$t->dropIndex(['setting_id']));
        Schema::table('growth_campaigns',fn(Blueprint $t)=>$t->dropColumn(['setting_id','owner_id']));
    }
};
