<?php

namespace App\Console\Commands;

use App\Models\AttendanceDevice;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceUser;
use App\Services\Hikvision\HikvisionDeviceResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Heals hikvision_devices.attendance_device_id after a device was deleted and
 * re-registered, and reports duplicate registry rows left by older releases.
 */
class AttendanceRepairDeviceLinks extends Command
{
    protected $signature = 'attendance:repair-device-links {--dry-run : Report what would change without writing}';

    protected $description = 'Re-point Hikvision device links at the current attendance registry rows';

    public function handle(HikvisionDeviceResolver $resolver): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $healed = 0;
        $broken = 0;

        HikvisionDevice::query()->orderBy('device_id')->each(function (HikvisionDevice $device) use ($resolver, $dryRun, &$healed, &$broken): void {
            $before = $device->attendance_device_id;
            $valid = $before !== null && AttendanceDevice::query()->whereKey($before)->exists();

            if ($valid) {
                return;
            }

            $match = $this->match($device);
            if ($match === null) {
                $broken++;
                $this->line(sprintf('  %-16s pointer=%s  no registry row for this serial', $device->device_id, $before ?? 'null'));

                return;
            }

            $healed++;
            $this->line(sprintf('  %-16s pointer=%s -> %d (status=%s)', $device->device_id, $before ?? 'null', $match->id, $match->status));

            if (! $dryRun) {
                $resolver->attendanceDevice($device);
            }
        });

        $this->newLine();
        $this->info(sprintf('%d link(s) repaired, %d without a registry row%s.', $healed, $broken, $dryRun ? ' (dry run)' : ''));

        $this->reportDuplicates();
        $this->reportOrphanRoster();

        return self::SUCCESS;
    }

    private function match(HikvisionDevice $device): ?AttendanceDevice
    {
        $identifiers = array_values(array_unique(array_filter([
            trim((string) $device->device_id),
            trim((string) $device->serial_no),
        ])));

        foreach ($identifiers as $identifier) {
            $match = AttendanceDevice::query()
                ->where('device_type', 'hikvision')
                ->where(function ($query) use ($identifier): void {
                    $query->where('device_identifier', $identifier)->orWhere('device_sn', $identifier);
                })
                ->orderByRaw("case when status = 'approved' then 0 else 1 end")
                ->orderBy('id')
                ->first();

            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }

    private function reportDuplicates(): void
    {
        $duplicates = AttendanceDevice::query()
            ->select('device_type', 'device_identifier')
            ->whereNotNull('device_identifier')
            ->groupBy('device_type', 'device_identifier')
            ->havingRaw('count(*) > 1')
            ->get();

        if ($duplicates->isEmpty()) {
            return;
        }

        $this->newLine();
        $this->warn($duplicates->count().' identifier(s) still have duplicate registry rows. Re-run the uniqueness migration after deduping.');

        foreach ($duplicates->take(20) as $duplicate) {
            $this->line('  '.$duplicate->device_type.' / '.$duplicate->device_identifier);
        }
    }

    private function reportOrphanRoster(): void
    {
        $orphans = HikvisionDeviceUser::query()
            ->select('device_id')
            ->distinct()
            ->whereNotIn('device_id', HikvisionDevice::query()->select('device_id'))
            ->pluck('device_id');

        if ($orphans->isEmpty()) {
            return;
        }

        $this->newLine();
        $this->warn($orphans->count().' roster serial(s) have no Hikvision device row:');
        $this->line('  '.$orphans->take(20)->implode(', '));
        $this->line('  Rows: '.DB::table('hikvision_device_users')->whereIn('device_id', $orphans->all())->count());
    }
}
