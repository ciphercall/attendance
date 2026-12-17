<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('hr_settings');
        Schema::dropIfExists('shifts');
        Schema::dropIfExists('sectors');
    }

    public function down(): void
    {
        Schema::create('sectors', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code', 50)->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('hr_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('value')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
    }
};
