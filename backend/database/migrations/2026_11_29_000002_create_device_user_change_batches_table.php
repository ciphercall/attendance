<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('device_user_change_batches')) {
            Schema::create('device_user_change_batches', function (Blueprint $table): void {
                $table->id();
                // HRM sends the request id; a repeated delivery of the same
                // lifecycle event must not queue a second set of commands.
                $table->string('request_id', 80)->unique();
                $table->unsignedBigInteger('erp_employee_id')->nullable();
                $table->string('action', 10);
                $table->string('source', 40)->default('manual');
                $table->json('summary')->nullable();
                $table->timestamps();

                $table->index(['erp_employee_id', 'action']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('device_user_change_batches');
    }
};
