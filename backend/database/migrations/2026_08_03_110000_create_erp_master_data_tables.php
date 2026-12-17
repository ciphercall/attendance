<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_sectors', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name');
            $table->boolean('is_farm')->default(false);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('erp_departments', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('erp_designations', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->foreignId('department_id')->nullable()->constrained('erp_departments')->nullOnDelete();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('erp_employees', function (Blueprint $table): void {
            $table->unsignedBigInteger('erp_employee_id')->primary();
            $table->string('emp_id')->nullable()->index();
            $table->unsignedBigInteger('pin')->nullable()->index();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('sector_id')->nullable()->index();
            $table->string('department_name')->nullable();
            $table->string('designation_name')->nullable();
            $table->foreignId('department_id')->nullable()->constrained('erp_departments')->nullOnDelete();
            $table->foreignId('designation_id')->nullable()->constrained('erp_designations')->nullOnDelete();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_employees');
        Schema::dropIfExists('erp_designations');
        Schema::dropIfExists('erp_departments');
        Schema::dropIfExists('erp_sectors');
    }
};
