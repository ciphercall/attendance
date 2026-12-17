<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_fcm_tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id')->index();
            $table->string('fcm_token', 500);
            $table->string('device_id', 150)->nullable();
            $table->boolean('geo_tracking_enabled')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'fcm_token']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_fcm_tokens');
    }
};
