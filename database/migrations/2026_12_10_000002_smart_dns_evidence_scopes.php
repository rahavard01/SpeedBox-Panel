<?php

use App\Services\SmartDnsGamingEvidence;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    private const TABLE = 'speedbox_smart_dns_trials';

    public function up(): void
    {
        Schema::create('speedbox_smart_dns_comparisons', function (Blueprint $table) {
            $table->char('id', 32)->primary();
            $table->foreignId('service_id')->constrained('speedbox_smart_dns_instances')->cascadeOnDelete();
            $table->unsignedTinyInteger('step');
            $table->unsignedBigInteger('expires_at')->index();
            $table->json('plan');
        });
        Schema::table('speedbox_smart_dns_gaming_control', function (Blueprint $table) {
            $table->boolean('qa_only')->default(false);
            $table->json('qa_scope')->nullable();
        });
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->char('evidence_scope', 64)->nullable();
            $table->index(['service_id', 'evidence_scope', 'id'], 'smart_dns_scope_trials');
        });
        DB::table(self::TABLE)->select('id', 'observation')->whereNotNull('observation->network_scope')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                $scope = SmartDnsGamingEvidence::scope(json_decode($row->observation, true, flags: JSON_THROW_ON_ERROR));
                DB::table(self::TABLE)->where('id', $row->id)->update(['evidence_scope' => $scope]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('speedbox_smart_dns_comparisons');
        Schema::table('speedbox_smart_dns_gaming_control', fn (Blueprint $table) => $table->dropColumn(['qa_only', 'qa_scope']));
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropIndex('smart_dns_scope_trials');
            $table->dropColumn('evidence_scope');
        });
    }
};
