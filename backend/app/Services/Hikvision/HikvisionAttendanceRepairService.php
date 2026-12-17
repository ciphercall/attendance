<?php

namespace App\Services\Hikvision;

use App\Models\AttendanceRequest;
use App\Models\HikvisionAccessEvent;
use Illuminate\Support\Carbon;

/**
 * Hikvision counterpart of zkteco:repair-attendance-requests.
 *
 * Deliberately merge-only: it recomputes in/out from hikvision_access_events and
 * writes them into the day row, but never deletes a row and never clears a value
 * ZKTeco owns. A mixed row holds punches from both vendors, so a Hikvision repair
 * must not be allowed to destroy ZKTeco evidence.
 */
class HikvisionAttendanceRepairService
{
    /**
     * @return array{scanned: int, updated: int, skipped: int, changes: array<int, array<string, mixed>>}
     */
    public function repairDays(int $days = 14, bool $pretend = false, ?int $employeeId = null, ?string $from = null, ?string $to = null): array
    {
        $tz = (string) config('app.timezone');
        $days = max(1, $days);
        $since = Carbon::now($tz)->subDays($days)->startOfDay();

        // A ZKTeco terminal can open the day and a Hikvision terminal close it.
        // The row still says `zkteco`, so it used to be invisible to this repair
        // (which only scanned hikvision/mixed rows) and zkteco:repair could not
        // know about the Hikvision punch either. Include ZKTeco rows for the
        // employees that actually have Hikvision evidence in the window.
        //
        // `employee|date` is precomputed so a row without evidence that day is
        // skipped without a query; otherwise the wider scan becomes an N+1.
        $eventDays = [];
        foreach (HikvisionAccessEvent::query()
            ->where('event_category', 'access')
            ->whereNotNull('employee_id')
            ->where('event_time', '>=', $since)
            ->get(['employee_id', 'event_time']) as $event) {
            if ($event->event_time === null) {
                continue;
            }

            $eventDays[(int) $event->employee_id.'|'.$event->event_time->copy()->timezone($tz)->toDateString()] = true;
        }

        $employeesWithHikvisionEvents = array_values(array_unique(array_map(
            static fn (string $key): int => (int) strtok($key, '|'),
            array_keys($eventDays)
        )));

        $query = AttendanceRequest::query()
            ->whereDate('request_date', '>=', $since->toDateString())
            ->where(function ($builder) use ($employeesWithHikvisionEvents): void {
                $builder->whereIn('device_type', ['hikvision', 'mixed']);

                if ($employeesWithHikvisionEvents !== []) {
                    $builder->orWhere(function ($zkteco) use ($employeesWithHikvisionEvents): void {
                        $zkteco->where('device_type', 'zkteco')
                            ->whereIn('employee_id', $employeesWithHikvisionEvents);
                    });
                }
            })
            ->orderBy('request_date')
            ->orderBy('employee_id');

        if ($employeeId !== null && $employeeId > 0) {
            $query->where('employee_id', $employeeId);
        }

        if (is_string($from) && trim($from) !== '') {
            $query->whereDate('request_date', '>=', $from);
        }

        if (is_string($to) && trim($to) !== '') {
            $query->whereDate('request_date', '<=', $to);
        }

        $stats = ['scanned' => 0, 'updated' => 0, 'skipped' => 0, 'changes' => []];

        foreach ($query->cursor() as $request) {
            $stats['scanned']++;

            $rowKey = (int) $request->employee_id.'|'.Carbon::parse($request->request_date, $tz)->toDateString();
            if (! isset($eventDays[$rowKey])) {
                $stats['skipped']++;

                continue;
            }

            $change = $this->rebuildDay($request, $pretend);

            if ($change === null) {
                $stats['skipped']++;

                continue;
            }

            $stats['updated']++;
            $stats['changes'][] = $change;
        }

        return $stats;
    }

    /**
     * Recomputes in/out for one day from Hikvision access events.
     * Returns null when there is nothing to change (or no Hikvision evidence).
     *
     * @return array<string, mixed>|null
     */
    public function rebuildDay(AttendanceRequest $request, bool $pretend = false): ?array
    {
        $tz = (string) config('app.timezone');
        $date = Carbon::parse($request->request_date, $tz)->toDateString();

        $events = HikvisionAccessEvent::query()
            ->where('employee_id', $request->employee_id)
            ->where('event_category', 'access')
            ->whereDate('event_time', $date)
            ->orderBy('event_time')
            ->get(['event_time', 'in_out_status', 'major_type', 'minor_type']);

        if ($events->isEmpty()) {
            return null;
        }

        $graceSeconds = max(0, (int) config('hikvision.attendance_repair.future_grace_seconds', 120));

        $usable = $events->filter(function (HikvisionAccessEvent $event) use ($graceSeconds, $tz): bool {
            if ($event->event_time === null) {
                return false;
            }

            return ! $event->event_time->copy()->timezone($tz)
                ->gt(Carbon::now($tz)->addSeconds($graceSeconds));
        })->values();

        if ($usable->isEmpty()) {
            return null;
        }

        // Earliest usable punch is in; the latest later punch extends out.
        $earliest = $usable->first()->event_time->copy()->timezone($tz);
        $latest = $usable->last()->event_time->copy()->timezone($tz);

        $beforeIn = $request->requested_in_time;
        $beforeOut = $request->requested_out_time;

        $newIn = $beforeIn !== null && Carbon::parse($beforeIn, $tz)->lte($earliest)
            ? $beforeIn
            : $earliest;

        $newOut = $beforeOut;
        if ($latest->gt(Carbon::parse($newIn, $tz))) {
            $newOut = $beforeOut !== null && Carbon::parse($beforeOut, $tz)->gte($latest)
                ? $beforeOut
                : $latest;
        }

        $inChanged = (string) $beforeIn !== (string) $newIn;
        $outChanged = (string) $beforeOut !== (string) $newOut;

        if (! $inChanged && ! $outChanged) {
            return null;
        }

        $change = [
            'id' => $request->id,
            'employee_id' => $request->employee_id,
            'request_date' => $date,
            'device_type' => $request->device_type,
            'from_in' => $beforeIn,
            'to_in' => $newIn,
            'from_out' => $beforeOut,
            'to_out' => $newOut,
            'pretend' => $pretend,
        ];

        if ($pretend) {
            return $change;
        }

        $request->requested_in_time = $newIn;
        $request->requested_out_time = $newOut;

        // The day now holds a Hikvision punch. Marking it mixed keeps
        // zkteco:repair-attendance-requests from recomputing this row from
        // ZKTeco evidence only, which would clear the out restored here.
        if (strtolower((string) $request->device_type) === 'zkteco') {
            $request->device_type = 'mixed';
        }

        $request->save();

        return $change;
    }
}
