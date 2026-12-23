<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('growth_tools', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 24);
            $t->unsignedBigInteger('owner')->default(0);
            $t->boolean('enabled')->default(false);
            $t->json('rules');
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('since');
            $t->unique(['kind', 'owner']);
            $t->timestamps();
        });
        Schema::create('growth_events', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 24);
            $t->string('event_key', 120)->unique();
            foreach (['owner', 'setting', 'member', 'account', 'source', 'expiry', 'bytes', 'cost', 'sponsor'] as $k) {
                $t->unsignedBigInteger($k)->default(0);
            }
            $t->string('state', 24);
            $t->json('details');
            $t->timestamps();
            $t->index(['kind', 'state', 'expiry']);
            $t->index(['owner', 'kind', 'created_at']);
            $t->index(['member', 'kind', 'setting']);
            $t->index(['account', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('growth_events');
        Schema::dropIfExists('growth_tools');
    }
};
