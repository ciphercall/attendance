<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->mergeDuplicateRows();

        if (Schema::hasIndex('new_attendance_requests', 'new_attendance_requests_employee_request_date_unique')) {
            return;
        }

        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            $table->unique(
                ['employee_id', 'request_date'],
                'new_attendance_requests_employee_request_date_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('new_attendance_requests', function (Blueprint $table): void {
            $table->dropUnique('new_attendance_requests_employee_request_date_unique');
        });
    }

    private function mergeDuplicateRows(): void
    {
        $groups = DB::table('new_attendance_requests')
            ->select('employee_id', 'request_date', DB::raw('COUNT(*) as cnt'))
            ->groupBy('employee_id', 'request_date')
            ->havingRaw('COUNT(*) > ?', [1])
            ->get();

        foreach ($groups as $group) {
            $rows = DB::table('new_attendance_requests')
                ->where('employee_id', $group->employee_id)
                ->whereDate('request_date', $group->request_date)
                ->orderByDesc('id')
                ->get();

            if ($rows->count() <= 1) {
                continue;
            }

            /** @var object $keep */
            $keep = $rows->first();
            $earliestIn = null;
            $latestOut = null;
            $bestStatus = 'pending';

            foreach ($rows as $row) {
                if ($row->requested_in_time !== null) {
                    $in = strtotime((string) $row->requested_in_time);
                    if ($earliestIn === null || $in < $earliestIn) {
                        $earliestIn = $in;
                        $keep->requested_in_time = $row->requested_in_time;
                    }
                }

                if ($row->requested_out_time !== null) {
                    $out = strtotime((string) $row->requested_out_time);
                    if ($latestOut === null || $out > $latestOut) {
                        $latestOut = $out;
                        $keep->requested_out_time = $row->requested_out_time;
                    }
                }

                $bestStatus = $this->bestStatus($bestStatus, (string) $row->status);

                $existingType = strtolower((string) ($keep->device_type ?? ''));
                $incomingType = strtolower((string) ($row->device_type ?? ''));
                if ($existingType !== '' && $incomingType !== '' && $existingType !== $incomingType) {
                    $keep->device_type = 'mixed';
                }
            }

            DB::table('new_attendance_requests')
                ->where('id', $keep->id)
                ->update([
                    'requested_in_time' => $keep->requested_in_time,
                    'requested_out_time' => $keep->requested_out_time,
                    'status' => $bestStatus,
                    'device_type' => $keep->device_type,
                    'updated_at' => now(),
                ]);

            $deleteIds = $rows->pluck('id')->filter(fn ($id) => (int) $id !== (int) $keep->id)->all();
            if ($deleteIds !== []) {
                DB::table('new_attendance_requests')->whereIn('id', $deleteIds)->delete();
            }
        }
    }

    private function bestStatus(string $current, string $incoming): string
    {
        $rank = static fn (string $status): int => match (strtolower($status)) {
            'approved' => 2,
            'pending', 'requested' => 1,
            default => 0,
        };

        return $rank($incoming) > $rank($current) ? $incoming : $current;
    }
};
