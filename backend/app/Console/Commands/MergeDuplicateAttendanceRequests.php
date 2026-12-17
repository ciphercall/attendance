<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class MergeDuplicateAttendanceRequests extends Command
{
    protected $signature = 'attendance:merge-duplicate-days
        {--pretend : Show duplicate groups without merging}
        {--force : Apply merges (required when not using --pretend)}';

    protected $description = 'Merge duplicate new_attendance_requests rows that share employee_id + request_date';

    public function handle(): int
    {
        $pretend = (bool) $this->option('pretend');
        $force = (bool) $this->option('force');

        if (! $pretend && ! $force) {
            $this->error('Refusing to write without --force. Use --pretend to preview first.');

            return self::FAILURE;
        }

        $groups = DB::table('new_attendance_requests')
            ->select('employee_id', 'request_date', DB::raw('COUNT(*) as cnt'))
            ->groupBy('employee_id', 'request_date')
            ->havingRaw('COUNT(*) > ?', [1])
            ->orderBy('request_date')
            ->get();

        if ($groups->isEmpty()) {
            $this->info('No duplicate employee/day rows found.');

            return self::SUCCESS;
        }

        $this->warn('Found '.$groups->count().' duplicate employee/day group(s).');

        if ($pretend) {
            foreach ($groups as $group) {
                $this->line(sprintf(
                    'employee_id=%s request_date=%s rows=%s',
                    $group->employee_id,
                    $group->request_date,
                    $group->cnt
                ));
            }

            return self::SUCCESS;
        }

        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_08_11_160000_add_unique_employee_request_date_to_attendance_requests.php',
            '--force' => true,
        ]);

        $this->info(trim(Artisan::output()));
        $this->info('Duplicate rows merged and unique index applied.');

        return self::SUCCESS;
    }
}
