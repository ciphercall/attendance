<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hikvision_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_device_id')->nullable()->unique();
            $table->string('device_id')->unique();
            $table->string('serial_no')->nullable();
            $table->string('model')->nullable();
            $table->string('firmware')->nullable();
            $table->string('protocol_version')->nullable();
            $table->string('push_username')->nullable();
            $table->text('push_password')->nullable();
            $table->string('auth_salt', 64)->nullable();
            $table->unsignedInteger('auth_iterations')->default(500);
            $table->string('auth_challenge', 64)->nullable();
            $table->timestamp('auth_challenge_at')->nullable();
            $table->unsignedInteger('login_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->boolean('data_encryption')->default(false);
            $table->string('status', 30)->default('pending');
            $table->timestamp('last_registered_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->json('capabilities')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('last_seen_at');
        });

        Schema::create('hikvision_raw_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('endpoint');
            $table->string('http_method', 10);
            $table->string('device_id')->nullable()->index();
            $table->string('ip', 45)->nullable();
            $table->json('headers')->nullable();
            $table->longText('payload')->nullable();
            $table->boolean('payload_encrypted')->default(false);
            $table->unsignedInteger('payload_size')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('body_purged_at')->nullable();
            $table->timestamps();

            $table->index('created_at');
            $table->index('processed_at');
        });

        Schema::create('hikvision_device_users', function (Blueprint $table): void {
            $table->id();
            $table->string('device_id')->index();
            $table->string('employee_no');
            $table->unsignedBigInteger('employee_id')->nullable()->index();
            $table->string('name')->nullable();
            $table->string('card_no')->nullable();
            $table->string('password')->nullable();
            $table->unsignedInteger('privilege')->default(0);
            $table->unsignedInteger('group_id')->default(1);
            $table->boolean('disabled')->default(false);
            $table->longText('face_template')->nullable();
            $table->string('face_template_format')->nullable();
            $table->json('fingerprint_templates')->nullable();
            $table->string('status', 30)->default('active');
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'employee_no']);
        });

        Schema::create('hikvision_access_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('raw_log_id')->nullable();
            $table->string('event_hash', 64)->unique();
            $table->string('device_id')->index();
            $table->string('employee_no')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable()->index();
            $table->dateTime('event_time')->index();
            $table->unsignedInteger('major_type')->nullable();
            $table->unsignedInteger('minor_type')->nullable();
            $table->string('event_label')->nullable();
            $table->string('event_category', 30)->default('system')->index();
            $table->unsignedInteger('door_no')->nullable();
            $table->string('card_no')->nullable();
            $table->string('verify_mode')->nullable();
            $table->unsignedTinyInteger('in_out_status')->default(2);
            $table->unsignedBigInteger('serial_no')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->timestamps();

            $table->index(['device_id', 'event_time']);
        });

        Schema::create('hikvision_device_commands', function (Blueprint $table): void {
            $table->id();
            $table->string('device_id')->index();
            $table->string('employee_no')->nullable();
            $table->string('command_type', 60);
            $table->string('uuid', 64)->unique();
            $table->string('url', 255);
            $table->string('data_format', 20)->default('noData');
            $table->longText('command_data')->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('acked_at')->nullable();
            $table->unsignedInteger('result_status')->nullable();
            $table->string('result_code', 40)->nullable();
            $table->text('result_message')->nullable();
            $table->longText('result_data')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['device_id', 'status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hikvision_device_commands');
        Schema::dropIfExists('hikvision_access_events');
        Schema::dropIfExists('hikvision_device_users');
        Schema::dropIfExists('hikvision_raw_logs');
        Schema::dropIfExists('hikvision_devices');
    }
};
