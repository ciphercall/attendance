<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zkteco_raw_logs', function (Blueprint $table): void {
            $table->index('created_at', 'zkteco_raw_logs_created_at_index');
            $table->index(['device_sn', 'created_at'], 'zkteco_raw_logs_device_sn_created_at_index');
            $table->index(['endpoint', 'method', 'created_at'], 'zkteco_raw_logs_endpoint_method_created_at_index');
        });

        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            $table->index('request_date', 'new_attendance_requests_request_date_index');
            $table->index(['sector_id', 'request_date'], 'new_attendance_requests_sector_id_request_date_index');
            $table->index(['employee_id', 'request_date'], 'new_attendance_requests_employee_id_request_date_index');
            $table->index('status', 'new_attendance_requests_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('zkteco_raw_logs', function (Blueprint $table): void {
            $table->dropIndex('zkteco_raw_logs_created_at_index');
            $table->dropIndex('zkteco_raw_logs_device_sn_created_at_index');
            $table->dropIndex('zkteco_raw_logs_endpoint_method_created_at_index');
        });

        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            $table->dropIndex('new_attendance_requests_request_date_index');
            $table->dropIndex('new_attendance_requests_sector_id_request_date_index');
            $table->dropIndex('new_attendance_requests_employee_id_request_date_index');
            $table->dropIndex('new_attendance_requests_status_index');
        });
    }
};
