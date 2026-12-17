<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('new_attendance_devices', 'model')) {
            Schema::table('new_attendance_devices', function (Blueprint $table): void {
                // Same-model biometric propagation needs the model, not just the
                // vendor. Nullable because devices enrolled before this column
                // existed have no model recorded; the propagation service then
                // falls back to same-vendor only.
                $table->string('model', 60)->nullable()->after('device_type');
                $table->index('model');
            });
        }

        if (! Schema::hasColumn('device_user_sync_states', 'last_attempted_at')) {
            Schema::table('device_user_sync_states', function (Blueprint $table): void {
                $table->timestamp('last_attempted_at')->nullable()->after('last_synced_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('device_user_sync_states', 'last_attempted_at')) {
            Schema::table('device_user_sync_states', function (Blueprint $table): void {
                $table->dropColumn('last_attempted_at');
            });
        }

        if (Schema::hasColumn('new_attendance_devices', 'model')) {
            Schema::table('new_attendance_devices', function (Blueprint $table): void {
                $table->dropIndex(['model']);
                $table->dropColumn('model');
            });
        }
    }
};
