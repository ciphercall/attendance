<?php

namespace App\Console\Commands;

use App\Services\Devices\DeviceUserSyncService;
use App\Services\Erp\ErpApiClient;
use App\Services\Erp\ErpMasterDataSyncService;
use App\Services\Erp\ErpMasterSyncStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class DevicesNightlySync extends Command
{
    protected $signature = 'devices:nightly-sync';

    protected $description = 'Refresh approved employees from HRM, then queue every active employee onto every approved device';

    public function handle(
        ErpMasterDataSyncService $erpSync,
        ErpApiClient $erp,
        ErpMasterSyncStatus $status,
        DeviceUserSyncService $devices,
    ): int {
        if ($erp->isEnabled() && config('erp.master_sync.enabled', true)) {
            $status->running();

            try {
                $stats = $erpSync->sync(config('erp.token'), false);
                $status->finished($stats);

                $this->line(sprintf(
                    'Directory refresh: directory=%d employees=%d terminated=%d',
                    $stats['directory'] ?? 0,
                    $stats['employees'] ?? 0,
                    $stats['terminated'] ?? 0,
                ));

                Log::info('devices.nightly_sync.directory_refreshed', $stats);
            } catch (Throwable $exception) {
                // A failed directory refresh must never abort the device
                // push: the existing mirror is still the best roster we have.
                $status->failed($exception->getMessage());
                $this->warn('HRM directory refresh failed: '.$exception->getMessage());
                Log::warning('devices.nightly_sync.directory_refresh_failed', [
                    'error' => $exception->getMessage(),
                ]);
            }
        } else {
            $this->warn('ERP API or master sync is disabled; skipping the HRM directory refresh.');
        }

        $result = $devices->syncAll();

        $this->info(sprintf(
            'Device sync: queued=%d failed=%d skipped=%d employees=%d devices=%d',
            $result['queued'],
            $result['failed'],
            $result['skipped'],
            $result['employees'],
            $result['devices'],
        ));

        if (! empty($result['unreachable_devices'])) {
            $this->warn('Unreachable: '.implode(', ', $result['unreachable_devices']));
        }

        Log::info('devices.nightly_sync.finished', $result);

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
