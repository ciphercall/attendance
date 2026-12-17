<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            if (! Schema::hasColumn('new_attendance_requests', 'lat')) {
                $table->decimal('lat', 10, 7)->nullable()->after('requested_out_time');
            }
            if (! Schema::hasColumn('new_attendance_requests', 'lng')) {
                $table->decimal('lng', 10, 7)->nullable()->after('lat');
            }
            if (! Schema::hasColumn('new_attendance_requests', 'address')) {
                $table->string('address', 255)->nullable()->after('lng');
            }
        });
    }

    public function down(): void
    {
        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            foreach (['lat', 'lng', 'address'] as $column) {
                if (Schema::hasColumn('new_attendance_requests', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
