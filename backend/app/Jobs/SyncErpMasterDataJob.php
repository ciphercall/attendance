<?php

namespace App\Jobs;

use App\Services\Erp\ErpMasterDataSyncService;
use App\Services\Erp\ErpMasterSyncStatus;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The manual "Sync ERP employees" button on the Device User Sync page.
 *
 * Queue-backed on purpose: the sync walks every ERP sector over HTTP, and a
 * request that slow would sit on the Livewire worker until PHP's execution
 * limit. The page polls ErpMasterSyncStatus and shows the counts when done.
 */
class SyncErpMasterDataJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 900;

    public int $tries = 1;

    /**
     * The directory sync upserts and then sweeps; two overlapping runs can
     * interleave their sweeps. Guard it the same way the scheduled command is.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('erp-master-sync'))->expireAfter($this->timeout + 60),
        ];
    }

    public function handle(ErpMasterDataSyncService $sync, ErpMasterSyncStatus $status): void
    {
        $status->running();

        try {
            $stats = $sync->sync(config('erp.token'), false);
        } catch (Throwable $exception) {
            $status->failed($exception->getMessage());

            Log::warning('erp.master_sync.failed', [
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $status->finished($stats);

        Log::info('erp.master_sync.finished', $stats);
    }
}
