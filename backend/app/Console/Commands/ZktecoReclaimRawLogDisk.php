<?php

namespace App\Console\Commands;

use App\Services\ZKTeco\ZktecoDatabaseMaintenanceService;
use App\Services\ZKTeco\ZktecoReclaimProgress;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ZktecoReclaimRawLogDisk extends Command
{
    protected $signature = 'zkteco:reclaim-raw-log-disk
        {--pretend : Show current zkteco_raw_logs size without VACUUM FULL}
        {--force : Run VACUUM FULL (required when not using --pretend)}';

    protected $description = 'VACUUM FULL zkteco_raw_logs so pg_database_size can drop. Exclusive lock can 502 the site until it finishes. Run when devices are quiet.';

    public function handle(ZktecoDatabaseMaintenanceService $maintenance, ZktecoReclaimProgress $progress): int
    {
        $pretend = (bool) $this->option('pretend');
        $force = (bool) $this->option('force');

        if (! $pretend && ! $force) {
            $this->error('Refusing to VACUUM FULL without --force. Use --pretend to preview size first.');

            return self::FAILURE;
        }

        $driver = DB::connection()->getDriverName();
        $beforeRaw = $maintenance->rawLogRelationSizeBytes();
        $beforeDb = $maintenance->databaseSizeBytes();
        $this->line(sprintf(
            'zkteco_raw_logs size before: %s (%d bytes)',
            $this->formatBytes($beforeRaw),
            $beforeRaw
        ));
        $this->line(sprintf(
            'database size before: %s (%d bytes)',
            $this->formatBytes($beforeDb),
            $beforeDb
        ));

        if ($pretend) {
            if ($driver !== 'pgsql') {
                $this->warn('VACUUM FULL is PostgreSQL-only. Current driver: '.$driver);
            }
            $this->info('Pretend only: no VACUUM FULL.');

            return self::SUCCESS;
        }

        $progress->put('starting', [
            'before_raw_bytes' => $beforeRaw,
            'before_db_bytes' => $beforeDb,
            'message' => ZktecoReclaimProgress::STAGE_LABELS['starting'],
        ]);

        if ($driver !== 'pgsql') {
            $message = 'VACUUM FULL is PostgreSQL-only. Current driver: '.$driver;
            $this->warn($message);
            $progress->put('done', [
                'after_raw_bytes' => $beforeRaw,
                'after_db_bytes' => $beforeDb,
                'message' => $message,
            ]);

            return self::SUCCESS;
        }

        $this->warn('VACUUM FULL holds an exclusive lock. The site may 502 until it finishes.');
        $progress->put('waiting_lock', [
            'message' => ZktecoReclaimProgress::STAGE_LABELS['waiting_lock'],
        ]);

        $error = $maintenance->reclaimRawLogDiskFull();
        $afterRaw = $maintenance->rawLogRelationSizeBytes();
        $afterDb = $maintenance->databaseSizeBytes();
        $this->line(sprintf(
            'zkteco_raw_logs size after: %s (%d bytes)',
            $this->formatBytes($afterRaw),
            $afterRaw
        ));
        $this->line(sprintf(
            'database size after: %s (%d bytes)',
            $this->formatBytes($afterDb),
            $afterDb
        ));

        if ($error !== null) {
            $this->error('VACUUM FULL did not complete: '.$error);
            $progress->put('failed', [
                'after_raw_bytes' => $afterRaw,
                'after_db_bytes' => $afterDb,
                'error' => $error,
                'message' => $error,
            ]);

            return self::FAILURE;
        }

        $this->info('VACUUM FULL completed for zkteco_raw_logs.');
        $progress->put('done', [
            'after_raw_bytes' => $afterRaw,
            'after_db_bytes' => $afterDb,
            'message' => ZktecoReclaimProgress::STAGE_LABELS['done'],
        ]);

        return self::SUCCESS;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;
        $i = 0;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return sprintf('%.2f %s', $value, $units[$i]);
    }
}
