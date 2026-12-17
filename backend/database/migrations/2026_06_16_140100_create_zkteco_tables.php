<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zkteco_raw_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('endpoint', 100);
            $table->string('sn', 100)->nullable();
            $table->text('payload_preview')->nullable();
            $table->timestamps();
        });

        Schema::create('zkteco_access_events', function (Blueprint $table): void {
            $table->id();
            $table->string('device_sn', 100)->nullable();
            $table->string('pin', 50)->nullable();
            $table->dateTime('event_time')->nullable();
            $table->string('verify_type', 50)->nullable();
            $table->string('event', 50)->nullable();
            $table->timestamps();
        });

        Schema::create('zkteco_device_users', function (Blueprint $table): void {
            $table->id();
            $table->string('device_sn', 100);
            $table->unsignedBigInteger('employee_id');
            $table->string('pin', 32);
            $table->string('name');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zkteco_device_users');
        Schema::dropIfExists('zkteco_access_events');
        Schema::dropIfExists('zkteco_raw_logs');
    }
};
