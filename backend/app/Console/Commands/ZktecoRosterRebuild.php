<?php

namespace App\Console\Commands;

use App\Models\AttendanceDevice;
use App\Services\Devices\DeviceUserSyncService;
use App\Services\Devices\DeviceUserSyncStatusService;
use Illuminate\Console\Command;

/**
 * Ask a terminal for its full user list.
 *
 * The mirror only shrinks when a reply is reconciled, so a terminal that holds
 * more users than we ever imported shows a stale, too-small roster with no way
 * to refresh it on demand. This forces the query (superseding any active one)
 * and queues nothing destructive: the users who appear afterwards show up as
 * orphans for an operator to review, never as automatic deletions.
 */
class ZktecoRosterRebuild extends Command
{
    protected $signature = 'zkteco:roster-rebuild
        {serial? : Device serial number (omit to rebuild every approved device)}
        {--dry-run : List the devices that would be queried without queueing anything}';

    protected $description = 'Force a full user-list re-read from ZKTeco terminals so the local roster mirror can be rebuilt';

    public function handle(): int
    {
        $serial = trim((string) $this->argument('serial'));
        $dryRun = (bool) $this->option('dry-run');

        $devices = AttendanceDevice::query()
            ->where('status', 'approved')
            ->whereIn('device_type', ['zkteco', 'hikvision'])
            ->when($serial !== '', fn ($query) => $query
                ->where('device_sn', $serial)
                ->orWhere('device_identifier', $serial))
            ->orderBy('id')
            ->get();

        if ($devices->isEmpty()) {
            $this->error($serial !== ''
                ? sprintf('No approved device matches "%s".', $serial)
                : 'No approved devices found.');

            return self::FAILURE;
        }

        $rows = $devices->map(fn (AttendanceDevice $device): array => [
            $device->id,
            (string) ($device->device_sn ?: $device->device_identifier),
            (string) $device->device_type,
            count(app(DeviceUserSyncStatusService::class)->deviceRoster($device)),
            $device->observed_user_high_water === null ? 'not observed' : (string) $device->observed_user_high_water,
        ])->all();

        $this->table(['id', 'serial', 'type', 'in app', 'highest seen'], $rows);

        if ($dryRun) {
            $this->info('Dry run: nothing was queued.');

            return self::SUCCESS;
        }

        $result = app(DeviceUserSyncService::class)->rebuildRoster($devices->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $this->info(sprintf(
            'Queued a full roster query for %d device(s); %d failed. Nothing was deleted on the terminals.',
            $result['queued'],
            $result['failed'],
        ));
        $this->line('The rosters refresh once the devices poll. Compare "in app" against "highest seen" above afterwards.');

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
