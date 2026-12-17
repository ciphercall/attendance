<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Record the roster size a terminal reports for itself.
 *
 * `registered_users_count` means "rows in our mirror", not "users on the
 * device". On one terminal those differed by more than 600 and nothing on the
 * device-user-sync page could show it, because no column held the device's own
 * figure. Nullable rather than defaulting to 0: "never reported" and "reports
 * zero users" are different facts, and the UI must not confuse them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('new_attendance_devices', function (Blueprint $table): void {
            $table->unsignedInteger('reported_user_count')->nullable()->after('registered_users_count');
            $table->timestamp('reported_user_count_at')->nullable()->after('reported_user_count');
        });
    }

    public function down(): void
    {
        Schema::table('new_attendance_devices', function (Blueprint $table): void {
            $table->dropColumn(['reported_user_count', 'reported_user_count_at']);
        });
    }
};
