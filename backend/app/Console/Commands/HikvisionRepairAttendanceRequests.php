<?php

namespace App\Console\Commands;

use App\Services\Hikvision\HikvisionAttendanceRepairService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class HikvisionRepairAttendanceRequests extends Command
{
    protected $signature = 'hikvision:repair-attendance-requests
        {--days= : Repair days within the last N days}
        {--from= : Only repair requests on or after this date (Y-m-d)}
        {--to= : Only repair requests on or before this date (Y-m-d)}
        {--employee-id= : Only repair this employee_id}
        {--pretend : Preview changes without writing}
        {--force : Run even when attendance repair is disabled in config}';

    protected $description = 'Rebuild Hikvision attendance in/out from stored hikvision_access_events (merge-only)';

    public function handle(HikvisionAttendanceRepairService $repair): int
    {
        if (! config('hikvision.attendance_repair.enabled', true) && ! $this->option('force')) {
            $this->info('Hikvision attendance repair is disabled. Use --force to run once.');

            return self::SUCCESS;
        }

        $days = $this->resolveDays();
        $employeeId = $this->option('employee-id');
        $employeeId = is_numeric($employeeId) ? (int) $employeeId : null;

        $pretend = (bool) $this->option('pretend');

        $from = $this->option('from');
        $to = $this->option('to');

        $stats = $repair->repairDays(
            $days,
            $pretend,
            $employeeId,
            is_string($from) ? $from : null,
            is_string($to) ? $to : null
        );

        foreach ($stats['changes'] as $change) {
            $this->line(sprintf(
                '%s #%d employee=%d %s device=%s in: %s -> %s | out: %s -> %s',
                $pretend ? '[pretend]' : 'repair',
                $change['id'],
                $change['employee_id'],
                $change['request_date'],
                $change['device_type'],
                $change['from_in'] ?? 'null',
                $change['to_in'] ?? 'null',
                $change['from_out'] ?? 'null',
                $change['to_out'] ?? 'null'
            ));
        }

        $this->info(sprintf(
            '%s: scanned %d, updated %d, skipped %d (days=%d)',
            $pretend ? 'Preview' : 'Done',
            $stats['scanned'],
            $stats['updated'],
            $stats['skipped'],
            $days
        ));

        if ($pretend) {
            $this->comment('No rows were written (--pretend).');
        }

        return self::SUCCESS;
    }

    private function resolveDays(): int
    {
        $days = $this->option('days');

        if (is_numeric($days)) {
            return max(1, (int) $days);
        }

        $from = $this->option('from');
        if (is_string($from) && trim($from) !== '') {
            try {
                $span = Carbon::parse($from)->diffInDays(Carbon::now(), true);

                return max(1, (int) $span);
            } catch (\Throwable) {
                // fall through to the configured window
            }
        }

        return max(1, (int) config('hikvision.attendance_repair.days', 14));
    }
}
