<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    private const TABLE = 'speedbox_outline_final_usage';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->unsignedBigInteger('id')->primary();
                $table->unsignedBigInteger('instance_id');
                $table->string('identity', 32)->unique();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('uploaded');
                $table->unsignedBigInteger('downloaded');
                $table->unsignedInteger('confirmed_at')->nullable();
                $table->index(['instance_id','id']);
            });
        }
        // Only rows whose owners were permanently removed, never expired subscriptions.
        DB::table('speedbox_outline_profiles')->whereNotExists(fn ($q) => $q->selectRaw('1')
            ->from('v2_user')->whereColumn('v2_user.id','speedbox_outline_profiles.user_id'))
            ->select('id')->chunkById(100, function ($rows) {
                DB::transaction(function () use ($rows) {
                    $keys = DB::table('speedbox_outline_profiles')->whereIn('id', $rows->pluck('id'))
                        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('v2_user')
                            ->whereColumn('v2_user.id','speedbox_outline_profiles.user_id'))
                        ->lockForUpdate()->get(['id','identity','user_id','instance_id','uploaded','downloaded']);
                    if (!$keys->count()) return;
                    DB::table(self::TABLE)->insert($keys->map(fn ($row) => (array)$row)->all());
                    DB::table('speedbox_outline_profiles')->whereIn('id', $keys->pluck('id'))->delete();
                });
            }, 'id');
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->exists()) throw new RuntimeException('Outline final accounting is pending.');
        Schema::dropIfExists(self::TABLE);
    }
};
