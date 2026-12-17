<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_user_templates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id')->index();
            $table->string('vendor', 20);
            $table->string('credential_type', 20);
            $table->unsignedSmallInteger('finger_id')->default(0);
            $table->longText('template')->nullable();
            $table->string('template_format')->nullable();
            $table->string('template_hash', 64)->nullable();
            $table->unsignedBigInteger('source_device_id')->nullable();
            $table->timestamp('captured_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'vendor', 'credential_type', 'finger_id']);
            $table->index(['vendor', 'credential_type']);
        });

        Schema::create('device_user_sync_states', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id')->index();
            $table->unsignedBigInteger('attendance_device_id')->index();
            $table->string('vendor', 20);
            $table->timestamp('pin_synced_at')->nullable();
            $table->timestamp('card_synced_at')->nullable();
            $table->timestamp('password_synced_at')->nullable();
            $table->timestamp('face_synced_at')->nullable();
            $table->timestamp('fingerprint_synced_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_status', 20)->default('pending');
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'attendance_device_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_user_sync_states');
        Schema::dropIfExists('device_user_templates');
    }
};
