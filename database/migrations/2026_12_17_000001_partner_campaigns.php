<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 16);
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->boolean('active')->default(true);
            $t->json('rules');
            $t->unsignedBigInteger('budget');
            $t->unsignedBigInteger('spent')->default(0);
            $t->unsignedBigInteger('reserved')->default(0);
            $t->unsignedInteger('revision')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        // Historical terms survive edits and stops until outstanding payments settle.
        Schema::create('partner_campaign_periods', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('campaign_id')->index();
            $t->string('kind', 16);
            $t->dateTime('opens');
            $t->dateTime('closes');
            $t->json('rules');
            $t->index(['kind', 'closes', 'opens'], 'partner_period_dates');
        });
        Schema::create('partner_campaign_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('campaign_id');
            $t->unsignedBigInteger('partner_id');
            $t->unsignedBigInteger('referee_id')->unique();
            $t->unsignedBigInteger('referral_id')->unique();
            $t->dateTime('joined_at');
            $t->dateTime('deadline');
            $t->json('steps');
            $t->unsignedBigInteger('volume')->default(0);
            $t->unsignedBigInteger('reserved');
            $t->boolean('closed')->default(false)->index();
            $t->index(['campaign_id', 'partner_id'], 'partner_entry_owner');
        });
        Schema::create('partner_campaign_rewards', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('campaign_id');
            $t->unsignedBigInteger('partner_id');
            $t->string('event_key', 100)->unique();
            $t->string('method', 16);
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('principal');
            $t->unsignedBigInteger('amount');
            $t->unsignedBigInteger('transaction_id')->unique();
            $t->dateTime('created_at')->index();
            $t->dateTime('notified_at')->nullable();
            $t->index(['campaign_id', 'partner_id'], 'partner_reward_owner');
        });
        Schema::create('partner_campaign_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('days')->default(90);
            $t->unsignedBigInteger('budget')->default(30000000);
            $t->boolean('notify')->default(true);
            $t->dateTime('checkpoint');
        });
        DB::table('partner_campaign_settings')->insert(['id' => 1, 'checkpoint' => now()]);
    }

    public function down(): void
    {
        foreach (['settings', 'rewards', 'entries', 'periods', 'campaigns'] as $part) {
            Schema::dropIfExists($part === 'campaigns' ? 'partner_campaigns' : 'partner_campaign_'.$part);
        }
    }
};
