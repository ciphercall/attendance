<?php

namespace App\Console\Commands;

use App\Models\ZktecoRawLog;
use App\Services\ZKTeco\ZktecoAnalyticsIngestionService;
use App\Services\ZKTeco\ZktecoPruneProgress;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ZktecoBackfillAnalytics extends Command
{
    protected $signature = 'zkteco:backfill-analytics {--chunk=500 : Number of raw logs to process per batch}';

    protected $description = 'Backfill parsed ZKTeco dashboard analytics tables from stored raw logs';

    public function handle(ZktecoAnalyticsIngestionService $ingestionService, ZktecoPruneProgress $progress): int
    {
        $chunk = max(50, (int) $this->option('chunk'));
        $processedLogs = 0;
        $ingestedAccessEvents = 0;
        $ingestedStatuses = 0;
        $failedLogs = 0;
        $query = $this->eligibleQuery();
        $total = (clone $query)->count();

        if ($progress->isActive()) {
            $progress->stage('backfill', 0, $total);
        }

        $query
            ->orderBy('id')
            ->chunkById($chunk, function ($logs) use ($ingestionService, $progress, $total, &$processedLogs, &$ingestedAccessEvents, &$ingestedStatuses, &$failedLogs) {
                foreach ($logs as $log) {
                    $processedLogs++;
                    $queryParams = is_array($log->query_params) ? $log->query_params : [];
                    $table = strtolower((string) ($queryParams['table'] ?? ''));

                    try {
                        if ($log->endpoint === '/iclock/cdata' && $table === 'rtlog') {
                            $ingestedAccessEvents += $ingestionService->ingestRtlog($log);
                            continue;
                        }

                        if ($log->endpoint === '/iclock/cdata' && $table === 'rtstate') {
                            $ingestedStatuses += $ingestionService->ingestRtstate($log);
                            continue;
                        }

                        if ($log->endpoint === '/iclock/querydata') {
                            $ingestedAccessEvents += $ingestionService->ingestTransactionQuery($log);
                        }
                    } catch (\Throwable $exception) {
                        $failedLogs++;
                        Log::warning('zkteco:backfill-analytics ingest failed', [
                            'raw_log_id' => $log->id,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }

                $progress->advance($processedLogs, $total);
                $this->output->write('.');
            });

        $progress->advance($processedLogs, $total);
        $this->newLine(2);
        $this->info("Processed {$processedLogs} raw logs");
        $this->info("Upserted {$ingestedAccessEvents} access-event rows");
        $this->info("Upserted {$ingestedStatuses} device-status rows");
        if ($failedLogs > 0) {
            $this->warn("Skipped {$failedLogs} raw logs that failed ingest");
        }

        return self::SUCCESS;
    }

    private function eligibleQuery(): Builder
    {
        $tableExpression = $this->jsonTextExtractSql('query_params', 'table');
        $tablenameExpression = $this->jsonTextExtractSql('query_params', 'tablename');

        return ZktecoRawLog::query()
            ->whereNotNull('raw_body')
            ->whereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('zkteco_access_events')
                    ->whereColumn('zkteco_access_events.raw_log_id', 'zkteco_raw_logs.id');
            })
            ->where(function ($query) use ($tableExpression, $tablenameExpression) {
                $query
                    ->where(function ($inner) use ($tableExpression) {
                        $inner
                            ->where('endpoint', '/iclock/cdata')
                            ->where('method', 'POST')
                            ->whereRaw("{$tableExpression} in ('rtlog', 'rtstate')");
                    })
                    ->orWhere(function ($inner) use ($tablenameExpression) {
                        $inner
                            ->where('endpoint', '/iclock/querydata')
                            ->where('method', 'POST')
                            ->whereRaw("lower({$tablenameExpression}) = 'transaction'");
                    });
            });
    }

    private function jsonTextExtractSql(string $column, string $key): string
    {
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'pgsql' => "({$column}->>'{$key}')",
            'sqlite' => "json_extract({$column}, '$.{$key}')",
            default => "JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$key}'))",
        };
    }
}
