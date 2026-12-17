<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A curated catalogue of terminal models, plus provenance for the model a
 * device carries.
 *
 * Why a table instead of free text: the same-model biometric rule groups
 * devices by this string, so a typo silently creates a second group and the
 * face fan-out quietly stops reaching a terminal. A catalogue keyed on a
 * normalised value makes that impossible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_models', function (Blueprint $table): void {
            $table->id();
            $table->string('vendor', 32);
            $table->string('name', 100);
            // Case/whitespace-insensitive key: the real grouping key.
            $table->string('name_key', 100);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['vendor', 'name_key']);
            $table->index(['vendor', 'name']);
        });

        Schema::table('new_attendance_devices', function (Blueprint $table): void {
            // 'reported' when the terminal answered a device-info query,
            // 'manual' when an operator registered it in the app.
            $table->string('model_source', 16)->nullable()->after('model');
            $table->timestamp('model_registered_at')->nullable()->after('model_source');
            $table->unsignedBigInteger('model_registered_by')->nullable()->after('model_registered_at');
        });
    }

    public function down(): void
    {
        Schema::table('new_attendance_devices', function (Blueprint $table): void {
            $table->dropColumn(['model_source', 'model_registered_at', 'model_registered_by']);
        });

        Schema::dropIfExists('device_models');
    }
};
