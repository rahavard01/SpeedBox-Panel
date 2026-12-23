<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_bot_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('setting_id')->constrained('user_bot_settings')->cascadeOnDelete();
            $table->string('title', 65);
            $table->string('mode', 12);
            $table->string('kind', 12);
            $table->unsignedTinyInteger('percent')->nullable();
            $table->string('code', 24)->nullable();
            $table->string('scope', 12);
            $table->json('plan_keys');
            $table->json('prices');
            $table->unsignedInteger('capacity');
            $table->unsignedInteger('buyer_limit')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->timestamps();
            $table->index(['setting_id', 'mode']);
        });

        Schema::table('user_bot_orders', function (Blueprint $table) {
            $table->foreignId('offer_id')->nullable()->constrained('user_bot_offers')->nullOnDelete();
            $table->dateTime('offer_receipt_deadline')->nullable();
            $table->index(['offer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('user_bot_orders', function (Blueprint $table) {
            $table->dropIndex(['offer_id', 'status']);
            $table->dropConstrainedForeignId('offer_id');
            $table->dropColumn('offer_receipt_deadline');
        });
        Schema::dropIfExists('user_bot_offers');
    }
};
