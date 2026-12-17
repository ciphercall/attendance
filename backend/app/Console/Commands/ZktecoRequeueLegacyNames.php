<?php

namespace App\Console\Commands;

use App\Models\AttendanceDevice;
use App\Services\Devices\DeviceUserSyncService;
use Illuminate\Console\Command;

/**
 * Re-push roster names that are still in a legacy format.
 *
 * The incremental sync reaches the rename attempt cap and stops, so a row like
 * `Abu Hanif (#94 · emp-193)` can sit in the old shape indefinitely. This is the
 * operator's explicit second decision, so it deliberately bypasses that cap —
 * the cap exists to stop an automatic loop, not to refuse a human.
 */
class ZktecoRequeueLegacyNames extends Command
{
    protected $signature = 'zkteco:re-push-legacy-names
        {serial? : Device serial number (omit to cover every approved ZKTeco device)}
        {--dry-run : Count what would be queued without queueing anything}';

    protected $description = 'Queue a rename for roster users whose stored name still uses the legacy (#12 · emp-111) format';

    public function handle(): int
    {
        $serial = trim((string) $this->argument('serial'));
        $dryRun = (bool) $this->option('dry-run');

        $devices = AttendanceDevice::query()
            ->where('status', 'approved')
            ->where('device_type', 'zkteco')
            ->when($serial !== '', fn ($query) => $query
                ->where('device_sn', $serial)
                ->orWhere('device_identifier', $serial))
            ->orderBy('id')
            ->get();

        if ($devices->isEmpty()) {
            $this->error($serial !== ''
                ? sprintf('No approved ZKTeco device matches "%s".', $serial)
                : 'No approved ZKTeco devices found.');

            return self::FAILURE;
        }

        $result = app(DeviceUserSyncService::class)->requeueLegacyNames(
            $devices->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            $dryRun,
        );

        $this->table(
            ['queued', 'left alone', 'mode'],
            [[$result['queued'], $result['skipped'], $dryRun ? 'dry run' : 'queued']],
        );

        if ($dryRun) {
            $this->info('Dry run: nothing was queued.');

            return self::SUCCESS;
        }

        $this->line('Rows left alone are either already in the current format or have no ERP employee to take a name from.');

        return self::SUCCESS;
    }
}
