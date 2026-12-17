<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('new_attendance_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('new_attendance_requests', 'face_verified')) {
                $table->boolean('face_verified')->nullable()->after('address');
            }
        });
    }

    public function down(): void
    {
        Schema::table('new_attendance_requests', function (Blueprint $table) {
            if (Schema::hasColumn('new_attendance_requests', 'face_verified')) {
                $table->dropColumn('face_verified');
            }
        });
    }
};
