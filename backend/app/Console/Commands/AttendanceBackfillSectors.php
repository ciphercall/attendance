<?php

namespace App\Console\Commands;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use Illuminate\Console\Command;

/**
 * Rows written before sector ownership moved to the employee still carry the
 * device's sector. This puts the employee's sector on the row and records the
 * device sector separately, so historical cross-sector punches show up in the
 * right team and report.
 */
class AttendanceBackfillSectors extends Command
{
    protected $signature = 'attendance:backfill-sectors
        {--days=90 : Only rebuild rows from the last N days (0 = every row)}
        {--dry-run : Report what would change without writing}';

    protected $description = 'Backfill attendance row sectors from the employee and the punching device';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $days = (int) $this->option('days');

        $deviceSectors = $this->deviceSectorMap();
        /** @var array<int, int|null> $employeeSectors */
        $employeeSectors = [];
        $changed = 0;

        $query = AttendanceRequest::query();
        if ($days > 0) {
            $query->whereDate('request_date', '>=', now()->subDays($days)->toDateString());
        }

        $query->chunkById(500, function ($rows) use ($dryRun, $deviceSectors, &$employeeSectors, &$changed): void {
            foreach ($rows as $row) {
                $updates = [];

                $identifier = (string) ($row->device_identifier ?? '');
                $deviceSector = $identifier !== '' ? ($deviceSectors[$identifier] ?? null) : null;
                if ($deviceSector !== null && (int) $row->device_sector_id !== $deviceSector) {
                    $updates['device_sector_id'] = $deviceSector;
                }

                $employeeId = (int) $row->employee_id;
                if ($employeeId > 0) {
                    if (! array_key_exists($employeeId, $employeeSectors)) {
                        $employeeSectors[$employeeId] = ErpEmployee::query()
                            ->where('erp_employee_id', $employeeId)
                            ->value('sector_id');
                    }

                    $employeeSector = $employeeSectors[$employeeId];
                    if ($employeeSector !== null && (int) $row->sector_id !== (int) $employeeSector) {
                        $updates['sector_id'] = (int) $employeeSector;
                    }
                }

                if ($updates === []) {
                    continue;
                }

                $changed++;

                if ($dryRun) {
                    if ($changed <= 50) {
                        $this->line(sprintf(
                            '  #%d %s employee=%d sector %s -> %s device_sector %s -> %s',
                            $row->id,
                            $row->request_date,
                            $employeeId,
                            $row->sector_id ?? '—',
                            $updates['sector_id'] ?? $row->sector_id ?? '—',
                            $row->device_sector_id ?? '—',
                            $updates['device_sector_id'] ?? $row->device_sector_id ?? '—'
                        ));
                    }

                    continue;
                }

                AttendanceRequest::query()->whereKey($row->id)->update($updates);
            }
        });

        $this->info(sprintf('%d row(s) updated%s.', $changed, $dryRun ? ' (dry run)' : ''));

        return self::SUCCESS;
    }

    /**
     * @return array<string, int>
     */
    private function deviceSectorMap(): array
    {
        $map = [];

        $devices = AttendanceDevice::query()
            ->whereIn('device_type', ['zkteco', 'hikvision'])
            ->where('status', 'approved')
            ->get(['device_sn', 'device_identifier', 'sector_id']);

        foreach ($devices as $device) {
            $sectorId = (int) $device->sector_id;
            if ($sectorId <= 0) {
                continue;
            }

            foreach ([$device->device_identifier, $device->device_sn] as $identifier) {
                $identifier = trim((string) $identifier);
                if ($identifier !== '') {
                    $map[$identifier] = $sectorId;
                }
            }
        }

        return $map;
    }
}
