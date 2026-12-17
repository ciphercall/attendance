<?php

namespace App\Console\Commands;

use App\Services\Mobile\FirebaseGeoWakeService;
use Illuminate\Console\Command;

class ZktecoGeoFcmWake extends Command
{
    protected $signature = 'zkteco:geo-fcm-wake
        {--employee= : Limit wake to a single employee_id}
        {--pretend : Count eligible tokens without sending}';

    protected $description = 'Send FCM data geo_wake messages to devices with geo tracking enabled';

    public function handle(FirebaseGeoWakeService $service): int
    {
        $employee = $this->option('employee');
        $employeeId = is_numeric($employee) ? (int) $employee : null;
        $pretend = (bool) $this->option('pretend');

        if (! $service->isEnabled() && ! $pretend) {
            $this->warn('GEO_FCM_WAKE_ENABLED is false. Pass --pretend to dry-run, or enable the env flag.');

            return self::SUCCESS;
        }

        $result = $service->wakeEnabledTokens($employeeId, $pretend);

        foreach ($result['errors'] as $error) {
            $this->error($error);
        }

        $this->info(sprintf(
            '%s sent=%d failed=%d skipped=%d',
            $pretend ? 'Pretend' : 'Wake',
            $result['sent'],
            $result['failed'],
            $result['skipped']
        ));

        return empty($result['errors']) || $result['sent'] > 0
            ? self::SUCCESS
            : self::FAILURE;
    }
}
