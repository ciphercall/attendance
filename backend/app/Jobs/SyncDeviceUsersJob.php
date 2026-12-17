<?php

namespace App\Jobs;

use App\Services\Devices\DeviceUserSyncProgress;
use App\Services\Devices\DeviceUserSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * One bulk sync run: a set of employees against a set of devices.
 *
 * Queueing is a device-protocol term in this project (the terminals poll
 * `zkteco_device_commands` / `hikvision_device_commands`); this job is a real
 * Laravel queue job whose only outbound effect is writing those same rows. A
 * worker must be consuming this connection, or the run sits in `jobs` and the
 * page stays on "Queued — waiting for a worker" (see docs/PLESK_RUNTIME_RUNBOOK.md).
 */
class SyncDeviceUsersJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 1800;

    public int $tries = 2;

    /**
     * @param  list<int>  $employeeIds
     * @param  list<int>  $deviceIds
     * @param  array{mode?: string, biometrics?: bool, fan_out?: bool}  $options
     */
    public function __construct(
        public array $employeeIds,
        public array $deviceIds,
        public array $options = [],
    ) {}

    public function handle(DeviceUserSyncService $sync, DeviceUserSyncProgress $progress): void
    {
        $mode = (string) ($this->options['mode'] ?? 'selected');
        $employeeCount = count($this->employeeIds);
        $deviceCount = count($this->deviceIds);

        $progress->start($employeeCount, $deviceCount, $mode);
        $progress->stage('resolve', 0, max(1, $employeeCount * $deviceCount));

        try {
            $progress->stage('queue_users', 0, max(1, $employeeCount * $deviceCount));

            $done = 0;
            $queued = 0;
            $failed = 0;

            $result = $sync->syncEmployees(
                $this->employeeIds,
                $this->deviceIds,
                function (int $employeeId, $device, bool $ok) use ($progress, &$done, &$queued, &$failed, $employeeCount, $deviceCount): void {
                    $done++;
                    $ok ? $queued++ : $failed++;
                    // Advance in steps to keep cache writes reasonable on a big
                    // selection: every pair still counts, only every 10th writes.
                    if ($done % 10 === 0 || $done === $employeeCount * $deviceCount) {
                        $progress->advance($done, max(1, $employeeCount * $deviceCount), $queued, $failed);
                    }
                },
                ['force' => (bool) ($this->options['force'] ?? false)],
            );

            $progress->stage('fan_out', 0, 1);
            $progress->advance(
                $done,
                max(1, $employeeCount * $deviceCount),
                $result['queued'],
                $result['failed'],
                $result['skipped'] ?? 0,
                count($result['unreachable_devices'] ?? []),
            );
            $progress->finish('done');
        } catch (\Throwable $e) {
            $progress->finish('aborted', $e->getMessage());
            Log::error('device_sync.bulk_job_failed', [
                'employees' => $employeeCount,
                'devices' => $deviceCount,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
