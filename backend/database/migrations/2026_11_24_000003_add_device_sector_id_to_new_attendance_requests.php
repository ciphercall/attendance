<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('new_attendance_requests', 'device_sector_id')) {
            Schema::table('new_attendance_requests', function (Blueprint $table): void {
                $table->unsignedBigInteger('device_sector_id')->nullable()->index();
            });
        }

        $this->backfillRecentRows();
    }

    /**
     * Rows written before sector ownership moved to the employee carry the
     * device's sector. Repairing them is part of the deploy so cross-sector
     * punches show up in the right team and report without an operator command.
     * Only machine rows from the retention window are touched; the artisan
     * command handles deeper history.
     */
    private function backfillRecentRows(): void
    {
        if (! Schema::hasColumn('new_attendance_requests', 'device_sector_id')) {
            return;
        }

        $since = now()->subDays(180)->toDateString();
        $deviceSectors = [];

        foreach (DB::table('new_attendance_devices')
            ->whereIn('device_type', ['zkteco', 'hikvision'])
            ->where('status', 'approved')
            ->whereNull('deleted_at')
            ->get(['device_sn', 'device_identifier', 'sector_id']) as $device) {
            $sectorId = (int) ($device->sector_id ?? 0);
            if ($sectorId <= 0) {
                continue;
            }

            foreach ([$device->device_identifier, $device->device_sn] as $identifier) {
                $identifier = trim((string) $identifier);
                if ($identifier !== '') {
                    $deviceSectors[$identifier] = $sectorId;
                }
            }
        }

        $employeeSectors = [];

        DB::table('new_attendance_requests')
            ->whereDate('request_date', '>=', $since)
            ->whereIn('device_type', ['zkteco', 'hikvision', 'mixed'])
            ->select(['id', 'employee_id', 'device_identifier', 'sector_id', 'device_sector_id'])
            ->chunkById(1000, function ($rows) use ($deviceSectors, &$employeeSectors): void {
                foreach ($rows as $row) {
                    $updates = [];

                    $identifier = trim((string) ($row->device_identifier ?? ''));
                    $deviceSector = $identifier !== '' ? ($deviceSectors[$identifier] ?? null) : null;
                    if ($deviceSector !== null && (int) $row->device_sector_id !== $deviceSector) {
                        $updates['device_sector_id'] = $deviceSector;
                    }

                    $employeeId = (int) $row->employee_id;
                    if ($employeeId > 0) {
                        if (! array_key_exists($employeeId, $employeeSectors)) {
                            $employeeSectors[$employeeId] = DB::table('erp_employees')
                                ->where('erp_employee_id', $employeeId)
                                ->value('sector_id');
                        }

                        $employeeSector = $employeeSectors[$employeeId];
                        if ($employeeSector !== null && (int) $row->sector_id !== (int) $employeeSector) {
                            $updates['sector_id'] = (int) $employeeSector;
                        }
                    }

                    if ($updates !== []) {
                        DB::table('new_attendance_requests')->where('id', $row->id)->update($updates);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            $table->dropIndex(['device_sector_id']);
            $table->dropColumn('device_sector_id');
        });
    }
};
