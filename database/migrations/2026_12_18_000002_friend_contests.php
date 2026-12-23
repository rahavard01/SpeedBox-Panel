<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('growth_contest_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('campaign_id');
            $table->unsignedBigInteger('setting_id');
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('sender');
            $table->unsignedBigInteger('recipient');
            $table->unsignedBigInteger('session_id');
            $table->timestamp('created_at');
            $table->timestamp('verified_at', 6)->nullable();
            $table->unsignedBigInteger('order_id')->nullable()->unique();
            $table->unique(['campaign_id', 'recipient']);
            $table->index(['setting_id', 'session_id', 'verified_at'], 'contest_pending');
            $table->index(['campaign_id', 'sender', 'verified_at'], 'contest_ranking');
        });

        Schema::create('growth_contest_prizes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('campaign_id');
            $table->unsignedBigInteger('sender');
            $table->unsignedInteger('place');
            $table->unsignedInteger('score');
            $table->unsignedBigInteger('amount');
            $table->string('notice', 16)->default('queued')->index();
            $table->timestamp('delivered_at')->nullable();
            $table->unique(['campaign_id', 'sender']);
            $table->unique(['campaign_id', 'place']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('growth_contest_prizes');
        Schema::dropIfExists('growth_contest_entries');
    }
};
