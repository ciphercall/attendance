<?php

namespace App\Console\Commands;

use App\Services\ZKTeco\ZktecoDatabaseMaintenanceService;
use Illuminate\Console\Command;

class ZktecoCleanupRawLogs extends Command
{
    protected $signature = 'zkteco:cleanup-raw-logs
        {--chunk=1000 : Number of rows to delete per batch}
        {--pretend : Show how many rows would be deleted without deleting them}';

    protected $description = 'Repair attendance, then delete processed raw-log metadata, old heartbeat rows, and leftover bodies';

    public function handle(ZktecoDatabaseMaintenanceService $maintenance): int
    {
        $chunk = max(100, (int) $this->option('chunk'));
        $pretend = (bool) $this->option('pretend');
        $options = ['chunk' => $chunk];

        if ($pretend) {
            $preview = $maintenance->preview(ZktecoDatabaseMaintenanceService::MODE_LIFECYCLE_CLEANUP, $options);
            foreach ($preview['counts'] as $table => $count) {
                $cutoff = $preview['cutoffs'][$table] ?? 'n/a';
                $this->line(sprintf('%s older than cutoff (%s): %d', $table, $cutoff, $count));
            }

            $this->info(sprintf(
                'Pretend only: %d rows would be deleted across %d plans.',
                $preview['total'],
                count($preview['counts'])
            ));

            return self::SUCCESS;
        }

        $result = $maintenance->run(ZktecoDatabaseMaintenanceService::MODE_LIFECYCLE_CLEANUP, $options);

        if (! empty($result['aborted'])) {
            $this->error('Attendance repair failed; aborting raw-log cleanup so punch data is not deleted.');

            return self::FAILURE;
        }

        foreach ($result['deleted'] as $table => $count) {
            $this->line(sprintf('%s deleted: %d', $table, $count));
        }

        $bodiesPurged = (int) ($result['bodies_purged'] ?? 0);
        if ($bodiesPurged > 0) {
            $this->line(sprintf('leftover raw_body values purged: %d', $bodiesPurged));
        }
        if (! empty($result['disk_reclaimed'])) {
            $this->line('PostgreSQL VACUUM ANALYZE completed for zkteco_raw_logs. File size drops only after zkteco:reclaim-raw-log-disk.');
        }

        $this->info(sprintf(
            'Lifecycle cleanup removed %d rows in %d ms.',
            $result['total_deleted'],
            $result['duration_ms']
        ));

        return self::SUCCESS;
    }
}
