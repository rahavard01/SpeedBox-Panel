<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    private const TABLE = 'speedbox_anyconnect_final_usage';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->unsignedBigInteger('instance_id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('uploaded');
                $table->unsignedBigInteger('downloaded');
                $table->unsignedInteger('confirmed_at')->nullable();
                $table->primary(['instance_id','user_id']);
            });
        }
        // Only rows whose owners were permanently removed, never expired subscriptions.
        DB::table('speedbox_anyconnect_accounts')->whereNotExists(fn ($q) => $q->selectRaw('1')
            ->from('v2_user')->whereColumn('v2_user.id','speedbox_anyconnect_accounts.user_id'))
            ->select('user_id')->chunkById(100, function ($rows) {
                DB::transaction(function () use ($rows) {
                    $keys = DB::table('speedbox_anyconnect_accounts')->whereIn('user_id', $rows->pluck('user_id'))
                        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('v2_user')
                            ->whereColumn('v2_user.id','speedbox_anyconnect_accounts.user_id'))
                        ->lockForUpdate()->get(['user_id','instance_id','uploaded','downloaded']);
                    if (!$keys->count()) return;
                    DB::table(self::TABLE)->insert($keys->map(fn ($row) => (array)$row)->all());
                    DB::table('speedbox_anyconnect_accounts')->whereIn('user_id', $keys->pluck('user_id'))->delete();
                });
            }, 'user_id');
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->exists()) throw new RuntimeException('AnyConnect final accounting is pending.');
        Schema::dropIfExists(self::TABLE);
    }
};
