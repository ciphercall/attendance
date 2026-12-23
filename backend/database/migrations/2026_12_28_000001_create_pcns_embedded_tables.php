<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pcns_notifications', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('user_id');
            $t->string('event_key');
            $t->integer('schema_version')->default(1);
            $t->string('record_type');
            $t->string('record_id');
            $t->string('company_ref')->nullable();
            $t->jsonb('title');
            $t->jsonb('body');
            $t->string('priority');
            $t->boolean('mandatory')->default(false);
            $t->timestamp('read_at')->nullable();
            $t->string('actor_ref')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'read_at', 'created_at']);
            $t->index(['user_id', 'created_at', 'id']);
            $t->index('event_key');
            $t->index(['record_type', 'record_id']);
        });
        Schema::create('pcns_events', function (Blueprint $t) {
            $t->id();
            $t->string('event_key');
            $t->integer('schema_version')->default(1);
            $t->string('record_type');
            $t->string('record_id');
            $t->string('company_ref')->nullable();
            $t->string('actor_ref')->nullable();
            $t->integer('recipient_count')->default(0);
            $t->string('status')->default('delivered');
            $t->timestamp('occurred_at');
            $t->timestamp('created_at');
            $t->index(['event_key', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pcns_events');
        Schema::dropIfExists('pcns_notifications');
    }
};
