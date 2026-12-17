<?php

namespace App\Console\Commands;

use App\Services\ZKTeco\ZktecoDatabaseMaintenanceService;
use App\Services\ZKTeco\ZktecoDeployStamps;
use App\Services\ZKTeco\ZktecoPruneProgress;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ZktecoPruneData extends Command
{
    protected $signature = 'zkteco:prune-data
        {--raw-days= : Retain raw audit logs for this many days}
        {--access-days= : Retain parsed access events for this many days}
        {--chunk=1000 : Number of rows to delete per batch}
        {--pretend : Show how many rows would be pruned without deleting them}';

    protected $description = 'Backfill analytics, repair attendance, prune old telemetry, and reclaim leftover raw_body disk';

    public function handle(ZktecoDatabaseMaintenanceService $maintenance, ZktecoPruneProgress $progress): int
    {
        $rawDays = $this->resolveRetentionDays('raw-days', 'zkteco.retention.raw_log_days');
        $accessDays = $this->resolveRetentionDays('access-days', 'zkteco.retention.access_event_days');
        $chunk = max(100, (int) $this->option('chunk'));
        $pretend = (bool) $this->option('pretend');

        if ($rawDays === null && $accessDays === null) {
            $this->line('Raw-log and access-event pruning are both disabled.');

            return self::SUCCESS;
        }

        $options = array_filter([
            'raw_days' => $rawDays,
            'access_days' => $accessDays,
            'chunk' => $chunk,
        ], fn ($value) => $value !== null);

        if ($pretend) {
            $preview = $maintenance->preview(ZktecoDatabaseMaintenanceService::MODE_SCHEDULED, $options);
            foreach ($preview['counts'] as $table => $count) {
                $cutoff = $preview['cutoffs'][$table] ?? 'n/a';
                $this->line(sprintf('%s older than cutoff (%s): %d', $table, $cutoff, $count));
            }

            $this->info(sprintf(
                'Pretend only: %d rows would be pruned across %d tables.',
                $preview['total'],
                count($preview['counts'])
            ));
            $remainingBodies = (int) ($preview['bodies']['remaining'] ?? 0);
            $this->line(sprintf('stored raw_body values that would be nulled: %d', $remainingBodies));

            return self::SUCCESS;
        }

        $this->logPruneIdentity();
        $progress->start();

        try {
            $progress->stage('backfill');
            if (! $this->backfillAnalytics()) {
                $this->abortPrune($progress, 'backfill_failed');

                return self::FAILURE;
            }

            $progress->stage('repair');
            $options['repair_enrich'] = false;
            $options['report_progress'] = true;
            $result = $maintenance->run(ZktecoDatabaseMaintenanceService::MODE_SCHEDULED, $options);

            if (! empty($result['aborted'])) {
                $reason = $this->abortReasonFromRepairResult($result);
                $this->abortPrune($progress, $reason);
                $this->error('Attendance repair failed; aborting prune so punch data is not deleted.');

                return self::FAILURE;
            }

            $progress->finish('done');
        } catch (\Throwable $exception) {
            $this->abortPrune($progress, $exception->getMessage());
            throw $exception;
        }

        foreach ($result['deleted'] as $table => $count) {
            $this->line(sprintf('%s pruned: %d', $table, $count));
        }

        $this->info(sprintf(
            'Pruned %d rows in %d ms.',
            $result['total_deleted'],
            $result['duration_ms']
        ));

        $bodiesPurged = (int) ($result['bodies_purged'] ?? 0);
        if ($bodiesPurged > 0) {
            $this->line(sprintf('leftover raw_body values purged: %d', $bodiesPurged));
        }
        if (! empty($result['disk_reclaimed'])) {
            $this->line('PostgreSQL VACUUM ANALYZE completed for zkteco_raw_logs. File size drops only after zkteco:reclaim-raw-log-disk.');
        }

        return self::SUCCESS;
    }

    private function resolveRetentionDays(string $option, string $configKey): ?int
    {
        $value = $this->option($option);

        if ($value === null || $value === '') {
            $value = config($configKey);
        }

        if (! is_numeric($value)) {
            return null;
        }

        $days = (int) $value;

        return $days > 0 ? $days : null;
    }

    private function logPruneIdentity(): void
    {
        $sha = app(ZktecoDeployStamps::class)->snapshot()['backend_short'] ?? null;
        $mtime = @filemtime(__FILE__);

        Log::info('zkteco:prune-data starting', [
            'backend_sha' => $sha,
            'command_mtime' => $mtime === false ? null : $mtime,
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function abortReasonFromRepairResult(array $result): string
    {
        $reason = (string) ($result['reason'] ?? 'attendance_repair_failed');
        if ($reason === '') {
            $reason = 'attendance_repair_failed';
        }

        $output = trim((string) ($result['repair_output'] ?? ''));
        if ($output === '') {
            return $reason;
        }

        $compact = preg_replace('/\s+/', ' ', $output) ?? $output;

        return $reason.': '.Str::limit($compact, 240);
    }

    private function abortPrune(ZktecoPruneProgress $progress, string $reason): void
    {
        Log::warning('zkteco:prune-data aborted', [
            'reason' => $reason,
        ]);
        $progress->finish('aborted', $reason);
    }

    private function backfillAnalytics(): bool
    {
        try {
            $exit = Artisan::call('zkteco:backfill-analytics');
            $output = trim(Artisan::output());
            if ($output !== '') {
                $this->line($output);
            }
            if ($exit !== 0) {
                $this->error('Analytics backfill failed; aborting prune so punch payloads are not deleted.');

                return false;
            }

            return true;
        } catch (\Throwable $exception) {
            Log::warning('zkteco:prune-data backfill failed', [
                'error' => $exception->getMessage(),
            ]);
            $this->error('Analytics backfill failed; aborting prune so punch payloads are not deleted.');

            return false;
        }
    }
}
