<?php

namespace App\Console\Commands;

use App\Services\Erp\ErpApiClient;
use App\Services\Erp\ErpMasterDataSyncService;
use App\Services\Erp\ErpMasterSyncStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ZktecoSyncErpMasterData extends Command
{
    protected $signature = 'zkteco:sync-erp-master-data
        {--pretend : Show counts without writing}
        {--force : Apply changes (required when not using --pretend)}';

    protected $description = 'Sync ERP sectors, departments, designations, and employees into local read-only mirrors';

    public function handle(ErpMasterDataSyncService $sync, ErpApiClient $erp, ErpMasterSyncStatus $status): int
    {
        $pretend = (bool) $this->option('pretend');
        $force = (bool) $this->option('force');

        if (! $pretend && ! $force) {
            $this->error('Refusing to write without --force. Use --pretend to preview first.');

            return self::FAILURE;
        }

        if (! $erp->isEnabled()) {
            $this->warn('ERP API is disabled; nothing to sync.');

            return self::SUCCESS;
        }

        try {
            $stats = $sync->sync(config('erp.token'), $pretend);
        } catch (Throwable $exception) {
            $this->error('ERP master data sync failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $mode = $pretend ? 'Pretend' : 'Applied';
        $summary = sprintf(
            '%s master sync: directory=%d sectors=%d departments=%d designations=%d employees=%d warmed=%d terminated=%d',
            $mode,
            $stats['directory'] ?? 0,
            $stats['sectors'],
            $stats['departments'],
            $stats['designations'],
            $stats['employees'],
            $stats['warmed'],
            $stats['terminated'] ?? 0
        );
        $this->info($summary);

        if (! $pretend) {
            // Same record the manual button writes, so the sync page always
            // shows the most recent reconciliation whoever triggered it.
            $status->finished($stats);
            Log::info('zkteco:sync-erp-master-data finished', $stats);
        }

        return self::SUCCESS;
    }
}
