<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('new_attendance_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('device_type', 30)->default('android');
            $table->date('request_date');
            $table->dateTime('requested_in_time')->nullable();
            $table->dateTime('requested_out_time')->nullable();
            $table->string('status', 30)->default('pending');
            $table->string('supervisor_status', 30)->nullable();
            $table->string('hr_status', 30)->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
        });

        Schema::create('attendance_supervisor_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('sector_id');
            $table->unsignedBigInteger('leader_employee_id');
            $table->unsignedBigInteger('subordinate_employee_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('new_attendance_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('device_sn')->nullable();
            $table->string('device_identifier')->nullable();
            $table->string('device_name')->nullable();
            $table->string('device_type', 30)->default('android');
            $table->unsignedBigInteger('sector_id')->nullable();
            $table->unsignedInteger('registered_users_count')->default(0);
            $table->string('status', 30)->default('pending');
            $table->timestamps();
        });

        Schema::create('sms_configs', function (Blueprint $table): void {
            $table->id();
            $table->string('provider');
            $table->string('api_key')->nullable();
            $table->string('sender')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_configs');
        Schema::dropIfExists('new_attendance_devices');
        Schema::dropIfExists('attendance_supervisor_assignments');
        Schema::dropIfExists('new_attendance_requests');
    }
};
