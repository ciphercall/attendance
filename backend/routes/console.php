<?php

use App\Pcns\Access;
use App\Pcns\Client;
use App\Pcns\Events;
use App\Pcns\Outbox;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

/*
|--------------------------------------------------------------------------
| PCNS (notifications)
|--------------------------------------------------------------------------
| The transactional outbox needs a sub-minute dispatcher so an accepted event
| reaches this instance's hub within seconds; reminders re-evaluate the
| detector candidates; the detector scan is one command for both catalog
| events (device presence every run, the absent sweep only after the daily
| cutoff — see Events::absentScanAllowed()). Every command is a no-op while
| PCNS_ENABLED=false, which is also why the schedule itself is gated.
*/

Artisan::command('pcns:dispatch {--limit=100} {--resume} {--force}', function () {
    if ($this->option('resume')) {
        cache()->forget('pcns-paused');
    }
    if (cache('pcns-paused')) {
        $this->error('Dispatch paused. Verify credentials before --resume.');

        return 1;
    }
    $i = 0;
    for (; $i < (int) $this->option('limit') && Outbox::dispatchOne((bool) $this->option('force')); $i++) {
    }
    $this->info("Attempted $i deliveries.");

    return 0;
})->purpose('Send queued PCNS outbox rows to the notification hub');

Artisan::command('pcns:reminders', function () {
    if (! config('pcns.enabled') || ! Schema::hasTable('pcns_rules')) {
        return 0;
    }
    foreach (Events::all() as $eventKey => $def) {
        if (empty($def['reminder_allowed'])) {
            continue;
        }
        $exists = DB::table('pcns_rules')
            ->where('enabled', true)
            ->where('event_key', $eventKey)
            ->where('reminder_minutes', '>', 0)
            ->exists();
        if (! $exists) {
            continue;
        }
        foreach (Events::reminderCandidates($eventKey) as $row) {
            $record = Events::eventRecord($eventKey, $row->id);
            if (! $record) {
                continue;
            }
            DB::transaction(function () use ($eventKey, $record) {
                Outbox::emit($eventKey, $record, [], true);
            });
        }
    }

    return 0;
})->purpose('Re-notify still-open PCNS conditions according to each rule reminder');

Artisan::command('pcns:scan', function () {
    if (! config('pcns.enabled')) {
        return 0;
    }
    Events::scan();
    $this->info('PCNS detector scan completed.');

    return 0;
})->purpose('Detect offline devices and absent employees for PCNS');

Artisan::command('pcns:sync-registry {--routes : Legacy alias}', function () {
    if (config('pcns.sandbox')) {
        $this->warn('Sandbox mode: registry sync skipped.');

        return 0;
    }
    $routes = [];
    foreach (Events::routes() as $key => $r) {
        $routes[] = [
            'route_key' => $key,
            'url_pattern' => $r['url_pattern'],
            'label' => $r['label'],
            'active' => true,
        ];
    }
    $types = [];
    foreach (Events::all() as $key => $def) {
        $types[] = [
            'event_key' => $key,
            'schema_version' => $def['schema_version'],
            'record_type' => $def['record_type'],
            'route_key' => $def['route_key'],
            'default_priority' => $def['default_priority'],
            'mandatory' => (bool) $def['mandatory'],
        ];
    }
    Client::sync(
        'applications/'.config('pcns.app').'/schema',
        ['routes' => $routes, 'event_types' => $types],
    );
    $this->info('Registry synced: '.count($routes).' routes, '.count($types).' event types.');

    return 0;
})->purpose('Register PCNS routes and event types with the hub');

Artisan::command('pcns:sync-catalog', function () {
    if (! config('pcns.enabled') || config('pcns.sandbox')) {
        return 0;
    }
    $users = Access::catalogUsers();
    foreach (array_chunk($users, 500) as $chunk) {
        Client::sync('applications/'.config('pcns.app').'/catalog', ['users' => $chunk]);
    }
    Client::sync(
        'applications/'.config('pcns.app').'/catalog',
        ['companies' => Access::catalogCompanies()],
    );
    $this->info('Catalog synced: '.count($users).' users.');

    return 0;
})->purpose('Upsert local users and companies into the PCNS hub catalog');

Artisan::command('pcns:demo-seed', function () {
    if (! Schema::hasTable('pcns_outbox')) {
        $this->error('Run php artisan migrate first.');

        return 1;
    }
    $device = DB::table('new_attendance_devices')
        ->whereNull('deleted_at')
        ->where('status', 'approved')
        ->orderBy('id')
        ->first()
        ?? DB::table('new_attendance_devices')->whereNull('deleted_at')->orderBy('id')->first();
    if (! $device) {
        $this->error('No attendance device found for the demo notification.');

        return 1;
    }
    DB::table('pcns_rules')->where('event_key', Events::deviceEvent())->update(['enabled' => true]);
    DB::transaction(function () use ($device) {
        $record = Events::device($device->id);
        if ($record) {
            Outbox::emit(Events::deviceEvent(), $record, ['dedupe_suffix' => 'demo:'.now()->timestamp]);
        }
    });
    if (! config('pcns.sandbox')) {
        foreach (range(1, 10) as $i) {
            if (! Outbox::dispatchOne(true)) {
                break;
            }
        }
    }
    $this->info("PCNS demo event queued for device #{$device->id}.");

    return 0;
})->purpose('Queue one sample device-offline notification (local verification)');

Artisan::command('pcns:bootstrap {--demo}', function () {
    $this->call('pcns:sync-registry');
    $this->call('pcns:sync-catalog');
    if ($this->option('demo')) {
        $this->call('pcns:demo-seed');
    }

    return 0;
})->purpose('Deploy-time PCNS registry + catalog sync');

if (config('pcns.enabled')) {
    Schedule::command('pcns:dispatch')->everyFiveSeconds()->withoutOverlapping();
    Schedule::command('pcns:reminders')->everyMinute()->withoutOverlapping();
    Schedule::command('pcns:scan')->everyFiveMinutes()->withoutOverlapping();
    Schedule::command('pcns:sync-catalog')->hourly()->withoutOverlapping();
}
