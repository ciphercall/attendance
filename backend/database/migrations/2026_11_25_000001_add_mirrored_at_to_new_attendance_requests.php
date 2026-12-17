<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('new_attendance_requests', 'mirrored_at')) {
            return;
        }

        // When this row was last accepted by HRM. Null means the day is still in
        // the mirror outbox; the scheduled sweep picks those rows up.
        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            $table->timestamp('mirrored_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('new_attendance_requests', 'mirrored_at')) {
            return;
        }

        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            $table->dropIndex(['mirrored_at']);
            $table->dropColumn('mirrored_at');
        });
    }
};
