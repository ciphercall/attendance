<?php

namespace App\Console\Commands;

use App\Services\Devices\DeviceUserChangeService;
use Illuminate\Console\Command;

class DevicesRetryUserChanges extends Command
{
    protected $signature = 'devices:retry-user-changes {--limit=200 : Maximum pending tasks to process in one run}';

    protected $description = 'Retry pending employee add/delete tasks on devices that were offline, one employee×device pair at a time';

    public function handle(DeviceUserChangeService $service): int
    {
        $result = $service->retryPending(max(1, (int) $this->option('limit')));

        $this->info(sprintf(
            'Device user changes: %d queued, %d still pending, %d expired.',
            $result['queued'],
            $result['pending'],
            $result['expired'],
        ));

        return self::SUCCESS;
    }
}
