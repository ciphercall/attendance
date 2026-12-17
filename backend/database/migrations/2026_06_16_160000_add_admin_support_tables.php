<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'status')) {
                $table->boolean('status')->default(true)->after('remember_token');
            }
        });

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

        Schema::create('user_activities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action');
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('log_activities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('level', 32)->default('info');
            $table->text('message');
            $table->json('context')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_activities');
        Schema::dropIfExists('user_activities');
        Schema::dropIfExists('hr_settings');
        Schema::dropIfExists('shifts');
        Schema::dropIfExists('sectors');

        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasColumn('users', 'status')) {
                $table->dropColumn('status');
            }
        });
    }
};
