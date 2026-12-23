<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('store_products', function (Blueprint $t) {
            $t->id();
            $t->string('category', 60);
            $t->string('title', 96);
            $t->string('kind', 20);
            $t->text('description')->nullable();
            $t->text('instructions')->nullable();
            $t->unsignedInteger('position')->default(1);
            $t->unsignedInteger('threshold')->default(3);
            $t->boolean('active')->default(true);
            $t->boolean('partners')->default(true);
            $t->unique(['category','title']);
            $t->timestamps();
        });
        Schema::create('store_models', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained('store_products');
            $t->string('label', 64);
            $t->unsignedBigInteger('cost');
            $t->boolean('active')->default(true);
            $t->unique(['product_id','label']);
            $t->timestamps();
        });
        Schema::create('store_channels', function (Blueprint $t) {
            $t->unsignedBigInteger('setting_id')->primary();
            $t->boolean('enabled')->default(false);
            $t->string('bot_id', 32);
        });
        Schema::create('store_prices', function (Blueprint $t) {
            $t->unsignedBigInteger('setting_id');
            $t->foreignId('model_id')->constrained('store_models');
            $t->unsignedBigInteger('cost');
            $t->unsignedInteger('stars');
            $t->string('description', 255)->nullable();
            $t->boolean('enabled');
            $t->primary(['setting_id','model_id']);
        });
        Schema::create('store_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('model_id')->constrained('store_models');
            $t->unsignedBigInteger('owner_id')->index();
            $t->unsignedBigInteger('setting_id')->nullable();
            $t->string('bot_id',32)->nullable();
            $t->string('chat',32)->nullable();
            $t->string('title');
            $t->string('kind',20);
            $t->text('instructions')->nullable();
            $t->string('note')->nullable();
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('cost');
            $t->unsignedInteger('stars')->nullable();
            $t->boolean('debit');
            $t->string('request_key',100)->unique();
            $t->string('payload',64)->unique();
            $t->string('charge')->nullable()->unique();
            $t->string('checkout')->nullable();
            $t->string('state',24);
            $t->timestamp('expires_at')->nullable();
            foreach (['paid','sent','failed','opened','delivered','refunded'] as $event) {
                $t->timestamp($event.'_at')->nullable();
            }
            $t->timestamps();
            $t->index(['setting_id','chat','id']);
            $t->index(['state','expires_at']);
        });
        Schema::create('store_units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('model_id')->constrained('store_models');
            $t->foreignId('order_id')->nullable()->constrained('store_orders');
            $t->char('fingerprint',64)->unique();
            $t->longText('secret');
            $t->boolean('blocked')->default(false);
            $t->timestamp('created_at');
            $t->index(['model_id','blocked','order_id']);
        });
    }

    public function down(): void
    {
        foreach (['units','orders','prices','channels','models','products'] as $table) {
            Schema::dropIfExists('store_'.$table);
        }
    }
};
