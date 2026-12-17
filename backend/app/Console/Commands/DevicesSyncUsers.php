<?php

namespace App\Console\Commands;

use App\Models\AttendanceDevice;
use App\Services\Devices\DeviceUserSyncService;
use Illuminate\Console\Command;

class DevicesSyncUsers extends Command
{
    protected $signature = 'devices:sync-users
        {--employee= : Comma-separated ERP employee ids}
        {--device= : Comma-separated attendance device ids}
        {--all-approved : Target every approved ZKTeco/Hikvision device}
        {--all : Sync every ERP employee, not just --employee}
        {--biometrics : Also ask each device for its face/fingerprint templates}
        {--dry-run : Print targets without queueing anything}';

    protected $description = 'Queue ERP users (and optionally biometrics) onto attendance devices';

    public function handle(DeviceUserSyncService $sync): int
    {
        $allEmployees = (bool) $this->option('all');
        $employeeIds = $this->ids((string) $this->option('employee'));

        if (! $allEmployees && $employeeIds === []) {
            $this->error('Pass --employee=<ids> or --all.');

            return self::FAILURE;
        }

        $deviceIds = $this->resolveDevices();

        if ($deviceIds === []) {
            $this->error('No approved devices matched.');

            return self::FAILURE;
        }

        if ($allEmployees) {
            $employeeIds = \App\Models\ErpEmployee::query()
                ->orderBy('erp_employee_id')
                ->pluck('erp_employee_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        if ($this->option('dry-run')) {
            $this->info('Employees: '.count($employeeIds).' · devices: '.count($deviceIds));
            foreach (AttendanceDevice::query()->whereIn('id', $deviceIds)->orderBy('id')->get() as $device) {
                $this->line(sprintf('#%d %s (%s)', $device->id, $device->deviceLabel(), $device->device_type));
            }

            return self::SUCCESS;
        }

        $result = $sync->syncEmployees($employeeIds, $deviceIds);

        if ($this->option('biometrics')) {
            $harvest = $sync->harvestBiometrics($deviceIds);
            $this->line(sprintf('Biometric queries: %d queued, %d failed.', $harvest['queried'], $harvest['failed']));
        }

        $this->info(sprintf(
            'Queued: %d, failed: %d (employees: %d, devices: %d).',
            $result['queued'],
            $result['failed'],
            $result['employees'],
            $result['devices'],
        ));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<int>
     */
    private function resolveDevices(): array
    {
        $query = AttendanceDevice::query()
            ->where('status', 'approved')
            ->whereIn('device_type', ['zkteco', 'hikvision']);

        if (! $this->option('all-approved')) {
            $requested = $this->ids((string) $this->option('device'));
            if ($requested === []) {
                return [];
            }

            $query->whereIn('id', $requested);
        }

        return $query->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @return list<int>
     */
    private function ids(string $raw): array
    {
        return array_values(array_filter(array_map(
            static fn (string $value): int => (int) trim($value),
            explode(',', $raw),
        )));
    }
}
