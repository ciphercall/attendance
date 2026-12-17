<?php

namespace App\Console\Commands;

use App\Jobs\MirrorMobileDayToHrm;
use App\Models\AttendanceRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class MirrorMobileAttendanceToHrm extends Command
{
    protected $signature = 'attendance:mirror-mobile
        {--days=30 : Mirror attendance days from the last N days}
        {--all : Ignore the date window (one-off backfill of stranded days)}
        {--dry-run : List the days that would be queued without queueing}';

    protected $description = 'Queue attendance days HRM does not have yet, mobile and machine (outbox for the HRM mirror)';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $all = (bool) $this->option('all');
        $since = Carbon::now((string) config('app.timezone'))->subDays($days)->toDateString();

        $query = AttendanceRequest::query()
            ->whereIn('request_type', ['self_punch', 'zkteco_daily_span', 'hikvision_daily_span'])
            // Same device filter as the job guard: queueing a row the job will
            // always skip leaves it unmirrored and re-queued on every run.
            ->whereIn('device_type', ['android', 'mixed', 'zkteco', 'hikvision'])
            ->where(function ($query): void {
                $query->whereNull('mirrored_at')
                    ->orWhereColumn('mirrored_at', '<', 'updated_at');
            })
            ->orderBy('id');

        // The window only bounds the scheduled sweep; --all is the rescue path
        // for days stranded by an outage or HRM rejection older than the window.
        // HRM intake dedupes by employee+day and stamps mirrored_at on
        // unchanged days, so re-posting is idempotent.
        if (! $all) {
            $query->whereDate('request_date', '>=', $since);
        }

        $rows = $query->get();

        if ($rows->isEmpty()) {
            $this->info('Nothing to mirror.');

            return self::SUCCESS;
        }

        $baseUrl = rtrim(trim((string) config('integration.hrm_base_url', '')), '/');
        $token = trim((string) config('integration.service_token', ''));

        if ($baseUrl === '' || $token === '') {
            $this->warn(sprintf(
                'HRM mirroring is not configured (INTEGRATION_HRM_BASE_URL / INTEGRATION_SERVICE_TOKEN); %d day(s) left in the outbox.',
                $rows->count(),
            ));

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $queued = 0;

        foreach ($rows as $row) {
            $this->line(sprintf(
                '%s employee %d %s in=%s out=%s',
                $dryRun ? '[dry-run]' : 'queue',
                (int) $row->employee_id,
                $row->request_date?->format('Y-m-d'),
                $row->requested_in_time?->format('Y-m-d H:i:s') ?? '-',
                $row->requested_out_time?->format('Y-m-d H:i:s') ?? '-',
            ));

            if ($dryRun) {
                continue;
            }

            MirrorMobileDayToHrm::dispatch((int) $row->id);
            $queued++;
        }

        $this->info(sprintf(
            '%s%d day(s) in the window, %d queued for mirroring.',
            $dryRun ? '[dry-run] ' : '',
            $rows->count(),
            $queued,
        ));

        return self::SUCCESS;
    }
}
