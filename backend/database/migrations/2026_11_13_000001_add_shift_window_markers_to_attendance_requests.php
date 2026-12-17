<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            if (! Schema::hasColumn('new_attendance_requests', 'late_minutes')) {
                $table->unsignedInteger('late_minutes')->default(0)->after('requested_out_time');
            }
            if (! Schema::hasColumn('new_attendance_requests', 'outside_window')) {
                $table->boolean('outside_window')->default(false)->after('late_minutes');
            }
            if (! Schema::hasColumn('new_attendance_requests', 'time_source')) {
                $table->string('time_source', 20)->nullable()->after('outside_window');
            }
        });
    }

    public function down(): void
    {
        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            foreach (['late_minutes', 'outside_window', 'time_source'] as $column) {
                if (Schema::hasColumn('new_attendance_requests', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
