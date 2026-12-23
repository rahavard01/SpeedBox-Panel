<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('speedbox_broadcast_bots', function (Blueprint $table) {
            $table->char('bot_key', 64)->primary();
        });
        Schema::create('speedbox_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->char('bot_key', 64);
            $table->char('request_key', 64)->nullable();
            $table->unsignedBigInteger('telegram_update_id')->nullable();
            $table->char('panel_key', 64)->nullable();
            $table->string('audience', 24);
            $table->unsignedBigInteger('scope_id');
            $table->unsignedBigInteger('session_limit')->default(0);
            $table->text('payload')->nullable();
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('available_at');
            $table->unsignedBigInteger('finished_at')->nullable();
            $table->unsignedBigInteger('lease_until')->default(0);
            $table->uuid('lease_owner')->nullable();
            $table->boolean('prepared')->default(false);
            $table->unsignedTinyInteger('outages')->default(0);
            $table->unique(['bot_key', 'request_key']);
            $table->index(['bot_key', 'finished_at']);
            $table->index(['bot_key', 'telegram_update_id', 'created_at'], 'speedbox_broadcast_update_idx');
            $table->index(['bot_key', 'panel_key', 'created_at'], 'speedbox_broadcast_panel_idx');
            $table->index(['finished_at', 'available_at', 'lease_until'], 'speedbox_broadcast_due_idx');
        });
        Schema::create('speedbox_broadcast_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('broadcast_id')->constrained('speedbox_broadcasts')->cascadeOnDelete();
            $table->string('chat_id', 24);
            $table->string('state', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('error', 32)->nullable();
            $table->unique(['broadcast_id', 'chat_id']);
            $table->index(['broadcast_id', 'state', 'id'], 'speedbox_broadcast_recipient_state_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('speedbox_broadcast_recipients');
        Schema::dropIfExists('speedbox_broadcasts');
        Schema::dropIfExists('speedbox_broadcast_bots');
    }
};
