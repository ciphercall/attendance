<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('new_attendance_devices', 'deleted_at')) {
            Schema::table('new_attendance_devices', function (Blueprint $table): void {
                $table->softDeletes();
            });
        }

        $this->dedupeByIdentifier();
        $this->healDeviceLinks();

        if (! Schema::hasIndex('new_attendance_devices', 'new_attendance_devices_type_identifier_unique')) {
            Schema::table('new_attendance_devices', function (Blueprint $table): void {
                $table->unique(
                    ['device_type', 'device_identifier'],
                    'new_attendance_devices_type_identifier_unique'
                );
            });
        }
    }

    public function down(): void
    {
        Schema::table('new_attendance_devices', function (Blueprint $table): void {
            if (Schema::hasIndex('new_attendance_devices', 'new_attendance_devices_type_identifier_unique')) {
                $table->dropUnique('new_attendance_devices_type_identifier_unique');
            }

            if (Schema::hasColumn('new_attendance_devices', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
        });
    }

    /**
     * One physical terminal must have exactly one registry row. Keep the row an
     * operator approved (else the oldest) and move everything that pointed at
     * the duplicates onto it, so the unique index can be created.
     */
    private function dedupeByIdentifier(): void
    {
        $duplicates = DB::table('new_attendance_devices')
            ->select('device_type', 'device_identifier')
            ->whereNotNull('device_identifier')
            ->groupBy('device_type', 'device_identifier')
            ->havingRaw('count(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            $ids = DB::table('new_attendance_devices')
                ->where('device_type', $duplicate->device_type)
                ->where('device_identifier', $duplicate->device_identifier)
                ->orderByRaw("case when status = 'approved' then 0 when status = 'pending' then 1 else 2 end")
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $keep = array_shift($ids);
            if ($keep === null || $ids === []) {
                continue;
            }

            foreach (DB::table('hikvision_devices')->whereIn('attendance_device_id', $ids)->pluck('id') as $pointerId) {
                $keepTaken = DB::table('hikvision_devices')
                    ->where('attendance_device_id', $keep)
                    ->where('id', '!=', $pointerId)
                    ->exists();

                DB::table('hikvision_devices')
                    ->where('id', $pointerId)
                    ->update(['attendance_device_id' => $keepTaken ? null : $keep]);
            }

            DB::table('device_user_sync_states')->whereIn('attendance_device_id', $ids)->delete();
            DB::table('new_attendance_devices')->whereIn('id', $ids)->delete();
        }
    }

    /**
     * A device deleted and re-registered before this release kept a pointer to a
     * row that no longer exists, which blocked every punch as
     * `device_not_approved`. Point those rows at the current registry row for
     * their serial so attendance starts flowing as soon as the code deploys.
     */
    private function healDeviceLinks(): void
    {
        DB::table('hikvision_devices')
            ->whereNotNull('attendance_device_id')
            ->orderBy('id')
            ->chunkById(200, function ($devices): void {
                foreach ($devices as $device) {
                    $valid = DB::table('new_attendance_devices')
                        ->where('id', $device->attendance_device_id)
                        ->whereNull('deleted_at')
                        ->exists();

                    if ($valid) {
                        continue;
                    }

                    $match = DB::table('new_attendance_devices')
                        ->where('device_type', 'hikvision')
                        ->whereNull('deleted_at')
                        ->where(function ($query) use ($device): void {
                            $query->where('device_identifier', $device->device_id);

                            if (filled($device->serial_no ?? null)) {
                                $query->orWhere('device_identifier', $device->serial_no);
                            }
                        })
                        ->orderByRaw("case when status = 'approved' then 0 else 1 end")
                        ->orderBy('id')
                        ->first();

                    if ($match !== null) {
                        DB::table('hikvision_devices')
                            ->where('id', $device->id)
                            ->update(['attendance_device_id' => $match->id]);
                    }
                }
            });
    }
};
