<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('user_bot_accounts')) {
            Schema::create('user_bot_accounts', function (Blueprint $t) {
                $t->id();
                $t->foreignId('session_id')->constrained('user_bot_sessions')->cascadeOnDelete();
                $t->unsignedBigInteger('user_id')->index();
                $t->text('account_sub_link');
                $t->string('alias', 30)->nullable();
                $t->bigInteger('expiry_warning_for')->nullable();
                $t->unsignedBigInteger('expiry_warning_account_id')->nullable();
                $t->timestamp('expiry_warning_sent_at')->nullable();
                $t->string('traffic_warning_for', 64)->nullable();
                $t->timestamp('traffic_warning_sent_at')->nullable();
                $t->unique(['session_id', 'user_id']);
            });
        }
        if (!Schema::hasColumn('user_bot_orders', 'requested_email')) {
            Schema::table('user_bot_orders', function (Blueprint $t) {
                $t->string('requested_email', 64)->nullable()->index();
                $t->unsignedBigInteger('target_user_id')->nullable()->index();
            });
        }

        // Keep the actual credential supplied at login. Never grant access by email alone.
        DB::table('user_bot_sessions as s')->join('v2_user as u', 'u.email', '=', 's.account_email')
            ->where('s.is_logged_in', 1)->whereNotNull('s.account_sub_link')
            ->select('s.*', 'u.id as account_id')->chunkById(250, function ($sessions) {
                $rows = [];
                foreach ($sessions as $s) {
                    if ((int) $s->telegram_chat_id <= 0 || ($s->telegram_user_id && (string) $s->telegram_user_id !== (string) $s->telegram_chat_id)) continue;
                    $snapshot = json_decode($s->account_snapshot ?? '', true);
                    if (isset($snapshot['id']) && (int) $snapshot['id'] !== (int) $s->account_id) continue;
                    $rows[] = [
                        'session_id' => $s->id, 'user_id' => $s->account_id,
                        'account_sub_link' => $s->account_sub_link,
                        'expiry_warning_for' => $s->expiry_warning_for ?? null,
                        'expiry_warning_account_id' => $s->expiry_warning_account_id ?? null,
                        'expiry_warning_sent_at' => $s->expiry_warning_sent_at ?? null,
                        'traffic_warning_for' => $s->traffic_warning_for ?? null,
                        'traffic_warning_sent_at' => $s->traffic_warning_sent_at ?? null,
                    ];
                }
                if ($rows) DB::table('user_bot_accounts')->insertOrIgnore($rows);
            }, 's.id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists('user_bot_accounts');
        Schema::table('user_bot_orders', fn (Blueprint $t) => $t->dropColumn(['requested_email', 'target_user_id']));
    }
};
