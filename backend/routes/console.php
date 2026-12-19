<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (config('zkteco.retention.prune_enabled', true)) {
    Schedule::command('zkteco:cleanup-raw-logs')->hourly();
    Schedule::command('zkteco:prune-data')
        ->dailyAt(config('zkteco.retention.schedule', '03:15'))
        ->withoutOverlapping()
        ->runInBackground();
}

if (config('hikvision.raw_logs.prune_enabled', true)) {
    Schedule::command('hikvision:prune')
        ->dailyAt(config('hikvision.raw_logs.prune_at', '03:30'))
        ->withoutOverlapping()
        ->runInBackground();
}

// A user_setup the device applied but never acked leaves the row pending
// forever. Sweep those, then ask each device for its user list so the local
// rows always match what the terminal actually holds.
if (config('hikvision.commands.reconcile_users', true)) {
    Schedule::command('hikvision:reconcile-users')
        ->everyTenMinutes()
        ->withoutOverlapping();
}

// Employee approve/terminate changes that hit an offline device — power cut,
// cable fault — are retried here. Each run replays only the pending
// employee×device tasks, never a roster resync.
if (config('devices.change_retry.enabled', true)) {
    $changeRetryEvery = max(1, (int) config('devices.change_retry.interval_minutes', 5));
    Schedule::command('devices:retry-user-changes')
        ->cron(sprintf('*/%d * * * *', $changeRetryEvery))
        ->withoutOverlapping();
}

if (config('zkteco.geo_fcm_wake.enabled', false)) {
    $geoWakeEvery = max(1, (int) config('zkteco.geo_fcm_wake.interval_minutes', 5));
    Schedule::command('zkteco:geo-fcm-wake')
        ->cron(sprintf('*/%d * * * *', $geoWakeEvery))
        ->withoutOverlapping();
}

if (config('hikvision.events.pull_enabled', true)) {
    $pullEvery = max(1, (int) config('hikvision.events.pull_interval_minutes', 5));
    $pullDays = max(1, (int) config('hikvision.events.pull_days', 1));
    Schedule::command(sprintf('hikvision:pull-events --days=%d', $pullDays))
        ->cron(sprintf('*/%d * * * *', $pullEvery))
        ->withoutOverlapping();
}

if (config('hikvision.attendance_repair.enabled', true)) {
    $hikRepairDays = max(1, (int) config('hikvision.attendance_repair.days', 14));
    Schedule::command(sprintf('hikvision:repair-attendance-requests --force --days=%d', $hikRepairDays))
        ->cron('*/15 * * * *')
        ->withoutOverlapping();
}

if (config('zkteco.attendance_repair.enabled', true)) {
    $repairEvery = max(1, (int) config('zkteco.attendance_repair.interval_minutes', 15));
    $repairDays = max(1, (int) config('zkteco.attendance_repair.days', 14));
    $repairCommand = sprintf(
        'zkteco:repair-attendance-requests --force --days=%d',
        $repairDays
    );
    // Keep clamp-future off the default schedule; enable only via ZKTECO_ATTENDANCE_REPAIR_CLAMP_FUTURE=true for a maintenance window.
    if (config('zkteco.attendance_repair.clamp_future', false)) {
        $repairCommand .= ' --clamp-future';
    }
    Schedule::command($repairCommand)
        ->cron(sprintf('*/%d * * * *', $repairEvery))
        ->withoutOverlapping();

    if (config('zkteco.attendance_repair.after_deploy_sha', true)) {
        Schedule::command('zkteco:repair-after-deploy-sha')
            ->everyMinute()
            ->withoutOverlapping();
    }
}

// Daily ERP master refresh. Gated twice on purpose: a disabled ERP has nothing
// to sync from, and the job writes, so a deployment opts in explicitly.
// `--force` is mandatory — the command refuses to write without it.
//
// This refreshes `erp_sectors.sector_code` and friends. It does NOT touch
// `mkt_*.sector_code`; run `php artisan marketing:backfill-sector-codes` for
// that (idempotent, only fills nulls).
if (config('erp.enabled') && config('erp.master_sync.enabled')) {
    Schedule::command('zkteco:sync-erp-master-data --force')
        ->dailyAt(config('erp.master_sync.schedule', '02:30'))
        ->withoutOverlapping()
        ->runInBackground();
}

// Nightly roster convergence: refresh the HRM approved directory, then push
// every active employee onto every approved device. Safety net for a missed
// HRM approval event or a device that was offline past the retry window.
// Incremental — only missing, renamed, or face-owing users are queued.
if (config('devices.nightly_sync.enabled', true)) {
    Schedule::command('devices:nightly-sync')
        ->dailyAt(config('devices.nightly_sync.schedule', '00:00'))
        ->withoutOverlapping()
        ->runInBackground();
}

// Mobile punches are mirrored to HRM, the single mobile sink. A day leaves the
// outbox only when HRM answers 2xx and `mirrored_at` is stamped. Registered
// unconditionally: the command itself warns and no-ops when integration is
// unconfigured, which keeps a missing token visible in logs instead of
// silently stranding the outbox.
Schedule::command('attendance:mirror-mobile --days=30')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Fills marketing sector_code values that were written before the column
// existed or by a client that posts only the Sales id/name. Idempotent and
// limited to nulls; runs after the ERP refresh.
if (config('sales.enabled')) {
    Schedule::command('marketing:backfill-sector-codes')
        ->dailyAt('02:45')
        ->withoutOverlapping();
}
