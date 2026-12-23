<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'user_bot_orders_setting_payment_confirmed_index';

    public function up(): void
    {
        if (!Schema::hasColumn('user_bot_orders', 'payment_confirmed_at')) {
            Schema::table('user_bot_orders', function (Blueprint $table) {
                $table->timestamp('payment_confirmed_at')->nullable();
            });
        }

        // Some completed card orders received a later SMS, so prefer the first recorded confirmation.
        $historical = <<<'SQL'
            CASE
                WHEN payment_method = 'crypto' AND crypto_paid_at IS NOT NULL THEN crypto_paid_at
                WHEN payment_method = 'card' AND card_sms_paid_at IS NOT NULL
                     AND (status <> 'done' OR approved_at IS NULL OR card_sms_paid_at < approved_at)
                    THEN card_sms_paid_at
                WHEN status = 'done' THEN approved_at
                WHEN payment_method = 'card' AND status = 'card_processing'
                    THEN card_processing_started_at
            END
            SQL;

        DB::table('user_bot_orders')->select('id')
            ->whereNull('payment_confirmed_at')
            ->whereRaw("({$historical}) IS NOT NULL")
            ->chunkById(1000, function ($rows) use ($historical) {
                DB::table('user_bot_orders')->whereIn('id', $rows->pluck('id'))
                    ->whereNull('payment_confirmed_at')
                    ->update(['payment_confirmed_at' => DB::raw($historical)]);
            });

        if (!Schema::hasIndex('user_bot_orders', self::INDEX)) {
            Schema::table('user_bot_orders', function (Blueprint $table) {
                $table->index(['setting_id', 'payment_confirmed_at', 'id'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        Schema::table('user_bot_orders', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
            $table->dropColumn('payment_confirmed_at');
        });
    }
};
