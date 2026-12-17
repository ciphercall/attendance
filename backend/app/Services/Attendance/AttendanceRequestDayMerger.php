<?php

namespace App\Services\Attendance;

use App\Models\AttendanceRequest;
use Illuminate\Support\Carbon;

class AttendanceRequestDayMerger
{
    public function destinationFor(int $employeeId, string $date, int $exceptId): ?AttendanceRequest
    {
        return AttendanceRequest::query()
            ->where('employee_id', $employeeId)
            ->whereDate('request_date', $date)
            ->where('id', '!=', $exceptId)
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    /**
     * Keep $destination; fold planned repair times and $source status/device into it.
     *
     * @param  array{request_date?: string, requested_in_time?: string|null, requested_out_time?: string|null}  $repair
     */
    public function mergeRepairInto(AttendanceRequest $destination, AttendanceRequest $source, array $repair): void
    {
        $hadOut = $destination->requested_out_time !== null;
        $destination->requested_in_time = $this->earliestTime([
            $destination->requested_in_time,
            $repair['requested_in_time'] ?? null,
        ]);
        if (! $hadOut) {
            $destination->requested_out_time = $repair['requested_out_time'] ?? null;
        }
        $destination->status = $this->bestStatus(
            (string) ($destination->status ?? 'pending'),
            (string) ($source->status ?? 'pending')
        );
        $destination->device_type = $this->mergedDeviceType(
            (string) ($destination->device_type ?? ''),
            (string) ($source->device_type ?? '')
        );
        $destination->save();
    }

    /**
     * @param  list<mixed>  $values
     */
    public function earliestTime(array $values): mixed
    {
        return $this->pickTime($values, true);
    }

    /**
     * @param  list<mixed>  $values
     */
    public function latestTime(array $values): mixed
    {
        return $this->pickTime($values, false);
    }

    public function bestStatus(string $current, string $incoming): string
    {
        $rank = static fn (string $status): int => match (strtolower($status)) {
            'approved' => 2,
            'pending', 'requested' => 1,
            default => 0,
        };

        return $rank($incoming) > $rank($current) ? $incoming : $current;
    }

    public function mergedDeviceType(string $keep, string $incoming): string
    {
        $keep = strtolower(trim($keep));
        $incoming = strtolower(trim($incoming));
        if ($keep === '') {
            return $incoming !== '' ? $incoming : 'zkteco';
        }
        if ($incoming === '' || $incoming === $keep) {
            return $keep;
        }

        return 'mixed';
    }

    /**
     * @param  list<mixed>  $values
     */
    private function pickTime(array $values, bool $earliest): mixed
    {
        $best = null;
        $bestTs = null;
        foreach ($values as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            try {
                $ts = Carbon::parse($value)->getTimestamp();
            } catch (\Throwable) {
                continue;
            }
            if ($bestTs === null || ($earliest ? $ts < $bestTs : $ts > $bestTs)) {
                $bestTs = $ts;
                $best = $value;
            }
        }

        return $best;
    }
}
