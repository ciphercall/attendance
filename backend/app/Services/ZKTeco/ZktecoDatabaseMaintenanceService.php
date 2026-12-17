<?php

namespace App\Services\ZKTeco;

use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceStatus;
use App\Models\ZktecoRawLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ZktecoDatabaseMaintenanceService
{
    public const MODE_OPTIMIZE = 'optimize';

    public const MODE_OLDER_THAN_DAYS = 'older_than_days';

    public const MODE_LIFECYCLE_CLEANUP = 'lifecycle_cleanup';

    public const MODE_SCHEDULED = 'scheduled';

    public const MODE_PURGE_BODIES = 'purge_bodies';

    /** @var list<string> */
    private const TERMINAL_COMMAND_STATUSES = ['acked', 'failed', 'expired'];

    /** @var array<string, array{model: class-string, date_column: string}> */
    private const TABLE_DEFINITIONS = [
        'zkteco_raw_logs' => [
            'model' => ZktecoRawLog::class,
            'date_column' => 'created_at',
        ],
        'zkteco_access_events' => [
            'model' => ZktecoAccessEvent::class,
            'date_column' => 'event_time',
        ],
        'zkteco_device_statuses' => [
            'model' => ZktecoDeviceStatus::class,
            'date_column' => 'status_time',
        ],
        'zkteco_device_commands' => [
            'model' => ZktecoDeviceCommand::class,
            'date_column' => 'created_at',
        ],
    ];

    /**
     * @return array<string, mixed>
     */
    public function storageOverview(): array
    {
        $tables = [];
        $zktecoBytes = 0;

        foreach (self::TABLE_DEFINITIONS as $table => $definition) {
            $sizeBytes = $this->tableSizeBytes($table);
            $rowCount = $definition['model']::query()->count();
            $zktecoBytes += $sizeBytes;

            $tables[] = [
                'table' => $table,
                'row_count' => $rowCount,
                'size_bytes' => $sizeBytes,
                'size_human' => $this->formatBytes($sizeBytes),
                'date_column' => $definition['date_column'],
            ];
        }

        usort($tables, fn (array $left, array $right) => $right['size_bytes'] <=> $left['size_bytes']);

        $databaseBytes = $this->databaseSizeBytes();

        return [
            'database' => [
                'size_bytes' => $databaseBytes,
                'size_human' => $this->formatBytes($databaseBytes),
            ],
            'zkteco_tables' => [
                'size_bytes' => $zktecoBytes,
                'size_human' => $this->formatBytes($zktecoBytes),
            ],
            'tables' => $tables,
            'retention' => $this->retentionConfig(),
            'lifecycle' => $this->lifecycleStats(),
        ];
    }

    /**
     * @return array<string, int>
     */
    public function lifecycleStats(): array
    {
        $graceHours = max(1, (int) config('zkteco.raw_log.processed_metadata_grace_hours', 48));
        $graceCutoff = now()->subHours($graceHours);

        return [
            'purged_body_rows' => ZktecoRawLog::query()->whereNotNull('body_purged_at')->count(),
            'heartbeat_rows' => ZktecoRawLog::query()->where('log_tier', ZktecoRawLogLifecycleService::TIER_HEARTBEAT)->count(),
            'processed_pending_delete' => ZktecoRawLog::query()
                ->whereNotNull('processed_at')
                ->whereNotNull('body_purged_at')
                ->where('body_purged_at', '<', $graceCutoff)
                ->count(),
            'leftover_body_rows' => app(ZktecoRawLogLifecycleService::class)->leftoverBodyQuery()->count(),
            'stored_body_rows' => ZktecoRawLog::query()->whereNotNull('raw_body')->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function preview(string $mode, array $options = []): array
    {
        if ($mode === self::MODE_PURGE_BODIES) {
            $count = app(ZktecoRawLogLifecycleService::class)->leftoverBodyQuery()->count();

            return [
                'mode' => $mode,
                'options' => $options,
                'cutoffs' => ['zkteco_raw_logs_bodies' => 'raw_body IS NOT NULL (processed_at or linked access events)'],
                'counts' => ['zkteco_raw_logs_bodies' => $count],
                'total' => $count,
            ];
        }

        $plans = $this->buildPlans($mode, $options);
        $counts = [];

        foreach ($plans as $table => $plan) {
            $counts[$table] = $plan['query']->count();
        }

        $preview = [
            'mode' => $mode,
            'options' => $options,
            'cutoffs' => collect($plans)->mapWithKeys(fn (array $plan, string $table) => [
                $table => $plan['cutoff']?->toDateTimeString(),
            ])->all(),
            'counts' => $counts,
            'total' => array_sum($counts),
        ];

        if ($mode === self::MODE_SCHEDULED) {
            $lifecycle = app(ZktecoRawLogLifecycleService::class);
            $preview['bodies'] = [
                'leftover' => $lifecycle->leftoverBodyQuery()->count(),
                'remaining' => $lifecycle->remainingBodyQuery()->count(),
            ];
        }

        return $preview;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function run(string $mode, array $options = []): array
    {
        $startedAt = microtime(true);
        $chunk = max(100, (int) ($options['chunk'] ?? 1000));
        $reportProgress = (bool) ($options['report_progress'] ?? false);
        $progress = app(ZktecoPruneProgress::class);

        if (! ($options['skip_repair'] ?? false)) {
            $enrich = (bool) ($options['repair_enrich'] ?? false);
            if ($reportProgress) {
                $progress->stage('repair', 0, 1);
            }
            $repairGate = app(AttendanceRepairGate::class);
            if (! $repairGate->repairBeforeDelete($enrich)) {
                return [
                    'mode' => $mode,
                    'options' => $options,
                    'aborted' => true,
                    'reason' => 'attendance_repair_failed',
                    'repair_output' => $repairGate->lastFailureDetail(),
                    'deleted' => [],
                    'total_deleted' => 0,
                    'bodies_purged' => 0,
                    'disk_reclaimed' => false,
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ];
            }
            if ($reportProgress) {
                $progress->stage('repair', 1, 1);
            }
        }

        if ($mode === self::MODE_PURGE_BODIES) {
            $bodiesPurged = $this->purgeLeftoverRawBodies($chunk);
            $diskReclaimed = $bodiesPurged > 0 && $this->reclaimRawLogDisk();

            return [
                'mode' => $mode,
                'options' => $options,
                'deleted' => [],
                'total_deleted' => 0,
                'bodies_purged' => $bodiesPurged,
                'disk_reclaimed' => $diskReclaimed,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ];
        }

        $plans = $this->buildPlans($mode, $options);
        $deleted = [];
        $planCount = max(1, count($plans));
        if ($reportProgress) {
            $progress->stage('delete', 0, $planCount);
        }
        $planIndex = 0;

        foreach ($plans as $table => $plan) {
            $deleted[$table] = $this->deleteInChunks(
                $plan['model'],
                clone $plan['query'],
                $chunk
            );
            $planIndex++;
            if ($reportProgress) {
                $progress->advance($planIndex, $planCount);
            }
        }

        $bodiesPurged = 0;
        if (in_array($mode, [self::MODE_LIFECYCLE_CLEANUP, self::MODE_SCHEDULED], true)) {
            if ($reportProgress) {
                $progress->stage('leftover', 0, 1);
            }
            $bodiesPurged = $this->purgeLeftoverRawBodies($chunk);
            if ($reportProgress) {
                $progress->stage('leftover', 1, 1);
            }
        }
        if ($mode === self::MODE_SCHEDULED && (bool) config('zkteco.retention.purge_unparsed_bodies_on_prune', true)) {
            if ($reportProgress) {
                $progress->stage('unparsed', 0, 1);
            }
            $bodiesPurged += $this->purgeRemainingRawBodies($chunk);
            if ($reportProgress) {
                $progress->stage('unparsed', 1, 1);
            }
        }

        $this->vacuumTables(array_keys($plans));
        $diskReclaimed = false;
        if ($bodiesPurged > 0 || $mode === self::MODE_SCHEDULED) {
            if ($reportProgress) {
                $progress->stage('vacuum', 0, 1);
            }
            $diskReclaimed = $this->reclaimRawLogDisk();
            if ($reportProgress) {
                $progress->stage('vacuum', 1, 1);
            }
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        return [
            'mode' => $mode,
            'options' => $options,
            'deleted' => $deleted,
            'total_deleted' => array_sum($deleted),
            'bodies_purged' => $bodiesPurged,
            'disk_reclaimed' => $diskReclaimed,
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function retentionConfig(): array
    {
        return [
            'raw_log_days' => (int) config('zkteco.retention.raw_log_days', 2),
            'access_event_days' => (int) config('zkteco.retention.access_event_days', 90),
            'device_status_days' => (int) config('zkteco.retention.device_status_days', 14),
            'command_days' => (int) config('zkteco.retention.command_days', 14),
            'default_purge_days' => (int) config('zkteco.retention.default_purge_days', 30),
            'allowed_purge_days' => config('zkteco.retention.allowed_purge_days', [1, 7, 14, 30]),
            'processed_metadata_grace_hours' => (int) config('zkteco.raw_log.processed_metadata_grace_hours', 48),
            'heartbeat_retention_hours' => (int) config('zkteco.raw_log.heartbeat_retention_hours', 48),
        ];
    }

    /**
     * @return list<int>
     */
    public function allowedPurgeDays(): array
    {
        $days = config('zkteco.retention.allowed_purge_days', [1, 7, 14, 30]);

        return array_values(array_map('intval', is_array($days) ? $days : [1, 7, 14, 30]));
    }

    public function normalizePurgeDays(int $days): int
    {
        $allowed = $this->allowedPurgeDays();

        if (! in_array($days, $allowed, true)) {
            throw new InvalidArgumentException('Invalid purge days option.');
        }

        return $days;
    }

    /**
     * Retention windows used by scheduled prune and dashboard Preview.
     *
     * @return array{raw_days?: int, access_days?: int}
     */
    public function scheduledOptions(): array
    {
        $options = [];
        $rawDays = (int) config('zkteco.retention.raw_log_days', 2);
        $accessDays = (int) config('zkteco.retention.access_event_days', 90);

        if ($rawDays > 0) {
            $options['raw_days'] = $rawDays;
        }
        if ($accessDays > 0) {
            $options['access_days'] = $accessDays;
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, array{model: class-string, query: Builder, cutoff: ?Carbon}>
     */
    private function buildPlans(string $mode, array $options): array
    {
        return match ($mode) {
            self::MODE_OPTIMIZE => $this->buildOptimizePlans(),
            self::MODE_OLDER_THAN_DAYS => $this->buildOlderThanDaysPlans(
                $this->normalizePurgeDays((int) ($options['days'] ?? config('zkteco.retention.default_purge_days', 30)))
            ),
            self::MODE_LIFECYCLE_CLEANUP => $this->buildLifecycleCleanupPlans(),
            self::MODE_SCHEDULED => $this->buildScheduledPlans($options),
            default => throw new InvalidArgumentException('Unsupported maintenance mode.'),
        };
    }

    /**
     * @return array<string, array{model: class-string, query: Builder, cutoff: ?Carbon}>
     */
    private function buildOptimizePlans(): array
    {
        $retention = $this->retentionConfig();
        $plans = [];

        $rawCutoff = now()->subDays($retention['raw_log_days']);
        $plans['zkteco_raw_logs'] = [
            'model' => ZktecoRawLog::class,
            'cutoff' => $rawCutoff,
            'query' => ZktecoRawLog::query()->where('created_at', '<', $rawCutoff),
        ];

        $statusCutoff = now()->subDays($retention['device_status_days']);
        $plans['zkteco_device_statuses'] = [
            'model' => ZktecoDeviceStatus::class,
            'cutoff' => $statusCutoff,
            'query' => ZktecoDeviceStatus::query()->where('status_time', '<', $statusCutoff),
        ];

        $commandCutoff = now()->subDays($retention['command_days']);
        $plans['zkteco_device_commands'] = [
            'model' => ZktecoDeviceCommand::class,
            'cutoff' => $commandCutoff,
            'query' => ZktecoDeviceCommand::query()
                ->whereIn('status', self::TERMINAL_COMMAND_STATUSES)
                ->where('created_at', '<', $commandCutoff),
        ];

        return $plans;
    }

    /**
     * @return array<string, array{model: class-string, query: Builder, cutoff: ?Carbon}>
     */
    private function buildOlderThanDaysPlans(int $days): array
    {
        $cutoff = now()->subDays($days);
        $plans = [];

        foreach (self::TABLE_DEFINITIONS as $table => $definition) {
            $plans[$table] = [
                'model' => $definition['model'],
                'cutoff' => $cutoff,
                'query' => $definition['model']::query()->where($definition['date_column'], '<', $cutoff),
            ];
        }

        return $plans;
    }

    /**
     * @return array<string, array{model: class-string, query: Builder, cutoff: ?Carbon}>
     */
    private function buildLifecycleCleanupPlans(): array
    {
        $graceHours = max(1, (int) config('zkteco.raw_log.processed_metadata_grace_hours', 48));
        $heartbeatHours = max(1, (int) config('zkteco.raw_log.heartbeat_retention_hours', 48));
        $processedCutoff = now()->subHours($graceHours);
        $heartbeatCutoff = now()->subHours($heartbeatHours);

        return [
            'zkteco_raw_logs_processed_metadata' => [
                'model' => ZktecoRawLog::class,
                'cutoff' => $processedCutoff,
                'query' => ZktecoRawLog::query()
                    ->whereNotNull('processed_at')
                    ->whereNotNull('body_purged_at')
                    ->where('body_purged_at', '<', $processedCutoff),
            ],
            'zkteco_raw_logs_heartbeat' => [
                'model' => ZktecoRawLog::class,
                'cutoff' => $heartbeatCutoff,
                'query' => ZktecoRawLog::query()
                    ->where('log_tier', ZktecoRawLogLifecycleService::TIER_HEARTBEAT)
                    ->where('created_at', '<', $heartbeatCutoff),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, array{model: class-string, query: Builder, cutoff: ?Carbon}>
     */
    private function buildScheduledPlans(array $options): array
    {
        $plans = $this->buildLifecycleCleanupPlans();

        $optimize = $this->buildOptimizePlans();
        $plans['zkteco_device_statuses'] = $optimize['zkteco_device_statuses'];
        $plans['zkteco_device_commands'] = $optimize['zkteco_device_commands'];

        $rawDays = $this->scheduledRetentionDays($options, 'raw_days', 'zkteco.retention.raw_log_days', 2);
        if ($rawDays !== null) {
            $rawCutoff = now()->subDays($rawDays);
            $plans['zkteco_raw_logs'] = [
                'model' => ZktecoRawLog::class,
                'cutoff' => $rawCutoff,
                'query' => ZktecoRawLog::query()->where('created_at', '<', $rawCutoff),
            ];
        }

        $accessDays = $this->scheduledRetentionDays($options, 'access_days', 'zkteco.retention.access_event_days', 90);
        if ($accessDays !== null) {
            $accessCutoff = now()->subDays($accessDays);
            $plans['zkteco_access_events'] = [
                'model' => ZktecoAccessEvent::class,
                'cutoff' => $accessCutoff,
                'query' => ZktecoAccessEvent::query()->where('event_time', '<', $accessCutoff),
            ];
        }

        return $plans;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function scheduledRetentionDays(array $options, string $key, string $configKey, int $default): ?int
    {
        $days = array_key_exists($key, $options)
            ? (int) $options[$key]
            : (int) config($configKey, $default);

        return $days > 0 ? $days : null;
    }

    /**
     * @param  class-string  $modelClass
     */
    private function deleteInChunks(string $modelClass, Builder $query, int $chunk): int
    {
        $deleted = 0;

        (clone $query)
            ->select('id')
            ->orderBy('id')
            ->chunkById($chunk, function ($rows) use ($modelClass, &$deleted) {
                $ids = $rows->pluck('id')->all();
                if ($ids === []) {
                    return;
                }

                $deleted += $modelClass::query()->whereIn('id', $ids)->delete();
            });

        return $deleted;
    }

    private function purgeLeftoverRawBodies(int $chunk): int
    {
        return $this->purgeBodiesFromQuery(
            app(ZktecoRawLogLifecycleService::class)->leftoverBodyQuery(),
            $chunk
        );
    }

    private function purgeRemainingRawBodies(int $chunk): int
    {
        return $this->purgeBodiesFromQuery(
            app(ZktecoRawLogLifecycleService::class)->remainingBodyQuery(),
            $chunk
        );
    }

    private function purgeBodiesFromQuery(Builder $query, int $chunk): int
    {
        if (! (bool) config('zkteco.raw_log.purge_body_after_ingest', true)) {
            return 0;
        }

        $purged = 0;
        $timestamp = now();

        $query
            ->select('id')
            ->orderBy('id')
            ->chunkById($chunk, function ($rows) use (&$purged, $timestamp) {
                $ids = $rows->pluck('id')->all();
                if ($ids === []) {
                    return;
                }

                $purged += ZktecoRawLog::query()->whereIn('id', $ids)->update([
                    'raw_body' => null,
                    'headers' => null,
                    'form_params' => null,
                    'processed_at' => $timestamp,
                    'body_purged_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            });

        return $purged;
    }

    /**
     * Daily prune / hourly cleanup: ANALYZE only. VACUUM FULL exclusive-locks
     * zkteco_raw_logs and can 502 php-fpm; use reclaimRawLogDiskFull() instead.
     */
    private function reclaimRawLogDisk(): bool
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() > 0) {
            return false;
        }

        try {
            DB::unprepared('VACUUM ANALYZE "zkteco_raw_logs"');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Exclusive rewrite of zkteco_raw_logs. Call only from zkteco:reclaim-raw-log-disk
     * when devices are quiet. lock_timeout aborts if iClock is holding the table.
     *
     * @return string|null Null on success; exception / skip message on failure.
     */
    public function reclaimRawLogDiskFull(): ?string
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return 'VACUUM FULL is PostgreSQL-only. Current driver: '.DB::connection()->getDriverName();
        }
        if (DB::transactionLevel() > 0) {
            return 'VACUUM FULL cannot run inside a transaction.';
        }

        try {
            DB::unprepared("SET lock_timeout = '30s'");
            DB::unprepared('VACUUM (FULL, ANALYZE) "zkteco_raw_logs"');

            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        } finally {
            try {
                DB::unprepared('RESET lock_timeout');
            } catch (\Throwable) {
                // Session may already be gone.
            }
        }
    }

    public function rawLogRelationSizeBytes(): int
    {
        return $this->tableSizeBytes('zkteco_raw_logs');
    }

    /**
     * @param  list<string>  $tables
     */
    private function vacuumTables(array $tables): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() > 0) {
            return;
        }

        $uniqueTables = array_values(array_unique(array_map(
            fn (string $key) => str_starts_with($key, 'zkteco_raw_logs') ? 'zkteco_raw_logs' : $key,
            $tables
        )));

        foreach ($uniqueTables as $table) {
            try {
                DB::statement(sprintf('VACUUM ANALYZE %s', $this->quoteIdentifier($table)));
            } catch (\Throwable) {
                // Best-effort only; cleanup already succeeded.
            }
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    public function databaseSizeBytes(): int
    {
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'pgsql' => (int) (DB::selectOne('SELECT pg_database_size(current_database()) AS size')->size ?? 0),
            'mysql' => (int) (DB::selectOne(
                'SELECT SUM(data_length + index_length) AS size FROM information_schema.tables WHERE table_schema = DATABASE()'
            )->size ?? 0),
            'sqlite' => $this->sqliteFileSizeBytes(),
            default => 0,
        };
    }

    private function tableSizeBytes(string $table): int
    {
        $driver = DB::connection()->getDriverName();

        try {
            return match ($driver) {
                'pgsql' => (int) (DB::selectOne(
                    sprintf("SELECT pg_total_relation_size('%s'::regclass) AS size", str_replace("'", "''", $table))
                )->size ?? 0),
                'mysql' => (int) (DB::selectOne(
                    'SELECT (data_length + index_length) AS size FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                    [$table]
                )->size ?? 0),
                'sqlite' => $this->sqliteTablePageEstimate($table),
                default => 0,
            };
        } catch (\Throwable) {
            return 0;
        }
    }

    private function sqliteFileSizeBytes(): int
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');
        if ($database === '' || $database === ':memory:') {
            return 0;
        }

        return is_file($database) ? (int) filesize($database) : 0;
    }

    private function sqliteTablePageEstimate(string $table): int
    {
        try {
            $stats = DB::selectOne('SELECT SUM(pgsize) AS size FROM dbstat WHERE name = ?', [$table]);

            return (int) ($stats->size ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = min((int) floor(log($bytes, 1024)), count($units) - 1);
        $value = $bytes / (1024 ** $power);

        return number_format($value, $power === 0 ? 0 : 2).' '.$units[$power];
    }
}
