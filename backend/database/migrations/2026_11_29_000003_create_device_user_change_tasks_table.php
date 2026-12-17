<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('device_user_change_tasks')) {
            Schema::create('device_user_change_tasks', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('batch_id');
                $table->unsignedBigInteger('attendance_device_id');
                $table->string('device_sn', 120)->nullable();
                $table->string('device_type', 20);
                $table->unsignedBigInteger('erp_employee_id');
                $table->string('pin', 60);
                $table->string('action', 10);
                $table->string('status', 20)->default('pending');
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('last_error', 60)->nullable();
                $table->timestamp('available_at')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();

                // The retry sweep only ever reads this pair of columns.
                $table->index(['status', 'available_at']);
                $table->index(['batch_id']);
                $table->index(['attendance_device_id', 'erp_employee_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('device_user_change_tasks');
    }
};
