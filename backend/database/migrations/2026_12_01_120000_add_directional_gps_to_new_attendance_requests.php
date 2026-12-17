<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Check-in and check-out need their own GPS fix.
 *
 * The local mirror of HRM's attendance day carried a single lat/lng/address
 * triple, so whichever punch landed last overwrote it and both sides of the
 * grid showed the same place. Device provenance is already directional here;
 * the location has to match.
 *
 * The legacy lat/lng/address columns stay and keep meaning "the check-in fix".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('new_attendance_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('new_attendance_requests', 'requested_in_lat')) {
                $table->decimal('requested_in_lat', 10, 7)->nullable()->after('address');
            }
            if (! Schema::hasColumn('new_attendance_requests', 'requested_in_lng')) {
                $table->decimal('requested_in_lng', 10, 7)->nullable()->after('requested_in_lat');
            }
            if (! Schema::hasColumn('new_attendance_requests', 'requested_in_address')) {
                $table->string('requested_in_address', 255)->nullable()->after('requested_in_lng');
            }
            if (! Schema::hasColumn('new_attendance_requests', 'requested_out_lat')) {
                $table->decimal('requested_out_lat', 10, 7)->nullable()->after('requested_in_address');
            }
            if (! Schema::hasColumn('new_attendance_requests', 'requested_out_lng')) {
                $table->decimal('requested_out_lng', 10, 7)->nullable()->after('requested_out_lat');
            }
            if (! Schema::hasColumn('new_attendance_requests', 'requested_out_address')) {
                $table->string('requested_out_address', 255)->nullable()->after('requested_out_lng');
            }
        });

        $this->seedDirectionalFromLegacy();
    }

    public function down(): void
    {
        Schema::table('new_attendance_requests', function (Blueprint $table) {
            foreach ([
                'requested_in_lat',
                'requested_in_lng',
                'requested_in_address',
                'requested_out_lat',
                'requested_out_lng',
                'requested_out_address',
            ] as $column) {
                if (Schema::hasColumn('new_attendance_requests', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    /**
     * Existing rows only ever held the shared fix, which is the check-in
     * location, so seeding the in-columns keeps today's grid unchanged.
     */
    private function seedDirectionalFromLegacy(): void
    {
        if (! Schema::hasColumn('new_attendance_requests', 'requested_in_lat')) {
            return;
        }
        if (! Schema::hasColumn('new_attendance_requests', 'lat')) {
            return;
        }

        DB::table('new_attendance_requests')
            ->whereNull('requested_in_lat')
            ->whereNotNull('lat')
            ->whereNotNull('lng')
            ->update([
                'requested_in_lat' => DB::raw('lat'),
                'requested_in_lng' => DB::raw('lng'),
                'requested_in_address' => DB::raw('address'),
            ]);
    }
};
