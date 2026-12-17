<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The declared `count` is a packet size, not a roster size.
 *
 * `reported_user_count` was filled from the `count` query parameter of a
 * user-table upload and rendered as "N on device". On VGU6251500098 it stored
 * 128 while the terminal held 1200+ — the reply is paginated, so `count`
 * describes one packet. The column name and its values both asserted something
 * the protocol cannot tell us, so both are replaced.
 *
 * The new columns hold an *observed high-water mark*: the largest number of
 * distinct PINs ever parsed from one accumulated reply. That is a lower bound,
 * never the terminal's true roster size.
 *
 * The existing values are cleared rather than carried over: 128 is a packet
 * size, and keeping it would leave the wrong number on screen until the next
 * reply happens to be larger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('new_attendance_devices', function (Blueprint $table): void {
            $table->renameColumn('reported_user_count', 'observed_user_high_water');
        });

        Schema::table('new_attendance_devices', function (Blueprint $table): void {
            $table->renameColumn('reported_user_count_at', 'observed_user_high_water_at');
        });

        DB::table('new_attendance_devices')->update([
            'observed_user_high_water' => null,
            'observed_user_high_water_at' => null,
        ]);
    }

    public function down(): void
    {
        Schema::table('new_attendance_devices', function (Blueprint $table): void {
            $table->renameColumn('observed_user_high_water', 'reported_user_count');
        });

        Schema::table('new_attendance_devices', function (Blueprint $table): void {
            $table->renameColumn('observed_user_high_water_at', 'reported_user_count_at');
        });
    }
};
