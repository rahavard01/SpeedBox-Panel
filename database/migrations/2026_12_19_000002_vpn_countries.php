<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        // NULL preserves the existing single-instance binding on every legacy account.
        foreach (['v2_plan','v2_user'] as $table) {
            if (!Schema::hasColumn($table, 'vpn_countries')) {
                Schema::table($table, fn (Blueprint $t) => $t->json('vpn_countries')->nullable());
            }
        }

        foreach (['openvpn','outline'] as $type) {
            $table = "speedbox_{$type}_profiles";
            if (!Schema::hasTable($table)) continue;
            $indexes = collect(Schema::getIndexes($table));
            if (!$indexes->contains(fn ($i) => $i['unique'] && $i['columns'] === ['user_id','instance_id','device'])) {
                Schema::table($table, fn (Blueprint $t) => $t->unique(['user_id','instance_id','device'], "sb_{$type}_country_device"));
            }
            foreach ($indexes as $i) {
                if ($i['unique'] && $i['columns'] === ['user_id','device']) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropUnique($i['name']));
                }
            }
        }

        foreach (['anyconnect','ipsec'] as $type) {
            $table = "speedbox_{$type}_accounts";
            if (!Schema::hasTable($table)) continue;
            $primary = collect(Schema::getIndexes($table))->firstWhere('primary', true);
            if (($primary['columns'] ?? []) === ['user_id','instance_id']) continue;
            if (DB::getDriverName() === 'sqlite') {
                DB::transaction(function () use ($table) {
                    $sql = DB::selectOne("SELECT sql FROM sqlite_master WHERE type='table' AND name=?", [$table])->sql;
                    $sql = preg_replace('/,\s*primary key\s*\(\s*["`]?user_id["`]?\s*\)/i', '', $sql);
                    $sql = preg_replace('/\bprimary key\b/i', '', $sql);
                    $sql = preg_replace('/\)\s*$/', ', primary key (user_id, instance_id))', $sql);
                    DB::statement("ALTER TABLE {$table} RENAME TO {$table}_old");
                    DB::statement($sql);
                    DB::statement("INSERT INTO {$table} SELECT * FROM {$table}_old");
                    DB::statement("DROP TABLE {$table}_old");
                    Schema::table($table, fn (Blueprint $t) => $t->index('instance_id'));
                });
            } else {
                DB::statement("ALTER TABLE {$table} DROP PRIMARY KEY, ADD PRIMARY KEY (user_id, instance_id)");
            }
        }
        if (!Schema::hasTable('speedbox_wg_country_slots')) {
            Schema::create('speedbox_wg_country_slots', function (Blueprint $t) {
                $t->unsignedBigInteger('instance_id');
                $t->unsignedBigInteger('user_id')->index();
                $t->unsignedSmallInteger('slots');
                $t->primary(['instance_id','user_id']);
            });
        }
        if (!Schema::hasColumn('user_bot_orders', 'wg_country_holds') && Schema::hasTable('user_bot_orders')) {
            Schema::table('user_bot_orders', fn (Blueprint $t) => $t->json('wg_country_holds')->nullable());
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Country profiles cannot be collapsed safely. Restore the pre-migration backup.');
    }
};
