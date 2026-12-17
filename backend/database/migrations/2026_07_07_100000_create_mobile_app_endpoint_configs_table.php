<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_app_endpoint_configs', function (Blueprint $table) {
            $table->id();
            $table->string('category', 20)->default('endpoint');
            $table->string('key')->unique();
            $table->string('label');
            $table->string('backend', 20)->nullable();
            $table->string('method', 10)->nullable();
            $table->text('path_or_value')->nullable();
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->text('notes')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['category', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_app_endpoint_configs');
    }
};
