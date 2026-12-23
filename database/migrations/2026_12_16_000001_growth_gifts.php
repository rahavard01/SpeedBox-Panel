<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('growth_settings', function (Blueprint $t) {
            $t->id();
            $t->json('costs');
        });
        DB::table('growth_settings')->insert(['id'=>1,'costs'=>json_encode([
            'gb'=>1500,'trial'=>500,'sale'=>1500,'minimum_profit'=>36000,'margin'=>20,'monthly'=>5000000,
        ])]);
        Schema::create('growth_campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('title', 65);
            $t->unsignedBigInteger('starts');
            $t->unsignedBigInteger('ends');
            $t->boolean('active')->default(false);
            $t->unsignedInteger('revision')->default(1);
            $t->json('rules');
            $t->timestamps();
        });
        Schema::create('growth_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('campaign_id');
            $t->unsignedBigInteger('setting_id');
            $t->unsignedBigInteger('owner_id');
            $t->unsignedInteger('revision');
            $t->unsignedBigInteger('limit_amount');
            $t->timestamps();
            $t->unique(['campaign_id','setting_id']);
        });
        Schema::create('growth_gifts', function (Blueprint $t) {
            $t->id();
            foreach (['campaign_id','setting_id','owner_id','sender','source_id','expires'] as $key) $t->unsignedBigInteger($key);
            $t->string('month', 7)->index();
            $t->char('secret_hash',64)->unique();
            $t->char('trial_hash',64)->nullable();
            $t->char('request_hash',64)->unique();
            $t->char('sender_key',64);
            $t->char('recipient_key',64)->nullable()->unique();
            $t->string('state',20)->default('issued');
            $t->json('snapshot');
            foreach (['recipient','activated','deadline','release_at','claim_by','claimed_on','notified','next_check','not_before_order'] as $key)
                $t->unsignedBigInteger($key)->nullable();
            $t->unsignedBigInteger('trial_id')->nullable()->unique();
            $t->unsignedBigInteger('order_id')->nullable()->unique();
            foreach (['reserved','spent','partner_cost','partner_spent','granted','revenue','commission','base_cost','trial_used'] as $key)
                $t->unsignedBigInteger($key)->default(0);
            $t->timestamps();
            $t->index(['campaign_id','setting_id']);
            $t->index(['setting_id','sender']);
            $t->index(['state','next_check']);
            $t->index('next_check');
            $t->index(['setting_id','recipient']);
            $t->index(['campaign_id','sender_key']);
        });
    }

    public function down(): void
    {
        foreach (['growth_gifts','growth_members','growth_campaigns','growth_settings'] as $table) Schema::dropIfExists($table);
    }
};
