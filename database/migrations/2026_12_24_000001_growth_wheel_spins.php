<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('growth_wheel_spins', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('setting_id');
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('campaign_id')->index();
            $table->unsignedBigInteger('player');
            $table->date('play_day');
            $table->unsignedTinyInteger('slot');
            $table->string('kind', 12);
            $table->string('prize');
            $table->unsignedInteger('mb')->default(0);
            $table->unsignedBigInteger('account_id')->nullable();
            $table->unsignedBigInteger('spent')->default(0);
            $table->unsignedBigInteger('held')->default(0);
            $table->json('rates')->nullable();
            $table->timestamps();
            $table->unique(['setting_id','player','play_day'], 'wheel_once_daily');
            $table->index(['owner_id','created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('growth_wheel_spins');
    }
};
