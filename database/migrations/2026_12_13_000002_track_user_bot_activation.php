<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_bot_settings', function (Blueprint $table) {
            $table->string('activation_state', 16)->nullable();
        });

        // Retain access for existing enabled bots and paused bots that received Telegram updates.
        DB::table('user_bot_settings')
            ->whereNotNull('bot_token')->where('bot_token', '<>', '')
            ->where(function ($query) {
                $query->where('is_enabled', true)->orWhereNotNull('owner_telegram_chat_id')
                    ->orWhereExists(function ($sessions) {
                        $sessions->selectRaw('1')->from('user_bot_sessions')
                            ->whereColumn('user_bot_sessions.setting_id', 'user_bot_settings.id');
                    });
            })
            ->update(['activation_state' => 'activated']);
    }

    public function down(): void
    {
        Schema::table('user_bot_settings', function (Blueprint $table) {
            $table->dropColumn('activation_state');
        });
    }
};
