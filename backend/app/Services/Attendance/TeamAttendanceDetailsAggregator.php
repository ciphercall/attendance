<?php

namespace App\Services\Attendance;

use App\Models\AttendanceRequest;
use App\Services\Erp\ErpApiClient;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TeamAttendanceDetailsAggregator
{
    /** Nearest captured ping accepted as the punch's GPS accuracy, in minutes. */
    private const GPS_MATCH_WINDOW_MINUTES = 120;

    /** Upper bound on pings examined for accuracy so a full roster cannot stall the grid. */
    private const MAX_GPS_PING_SCAN = 50000;

    /** @var array<int, array{name: string|null, start_time: string|null, end_time: string|null, grace_minutes: int}|null> */
    private array $shiftWindows = [];

    /** Ids already sent to the bulk endpoint; never re-asked within one request. */
    private array $shiftWindowsAttempted = [];

    public function __construct(private ErpApiClient $erpApi)
    {
    }

    /**
     * Overlay zkteco attendance requests onto ERP team-attendance-details payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function mergeLocalAttendanceRequests(array $payload, Request $request): array
    {
        $data = $payload['data'] ?? null;
        if (! is_array($data) || ! isset($data['employees']) || ! is_array($data['employees'])) {
            return $payload;
        }

        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        if (! is_string($startDate) || ! is_string($endDate)) {
            return $payload;
        }

        $sectorId = $request->filled('sector_id') ? (int) $request->input('sector_id') : null;
        $officeStart = trim((string) $request->input('office_start', '09:00'));
        $toleranceMinutes = max(0, (int) $request->input('tolerance_minutes', 15));
        $dayCount = $this->dayCountInRange($startDate, $endDate);
        $employeeIdFilter = $this->parseEmployeeIdFilter($request);

        $existingEmployeeIds = collect($data['employees'])
            ->pluck('employeeId')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();

        $localEmployeeIds = $this->findLocalEmployeeIds($startDate, $endDate, $sectorId, $employeeIdFilter);
        $missingEmployeeIds = array_values(array_diff($localEmployeeIds, $existingEmployeeIds));

        if ($employeeIdFilter !== null && $employeeIdFilter !== []) {
            $missingEmployeeIds = array_values(array_intersect($missingEmployeeIds, $employeeIdFilter));
        }

        $erpToken = $this->resolveErpToken($request);
        $includePlaceholders = ! $request->has('include_placeholders')
            || $request->boolean('include_placeholders');
        $addedEmployees = 0;

        if ($includePlaceholders && $missingEmployeeIds !== []) {
            $placeholders = $this->buildPlaceholderEmployees(
                $missingEmployeeIds,
                $startDate,
                $endDate,
                $sectorId,
                $dayCount,
                $erpToken
            );

            foreach ($placeholders as $placeholder) {
                $data['employees'][] = $placeholder;
                $addedEmployees++;
            }
        }

        $employeeIds = collect($data['employees'])
            ->pluck('employeeId')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($employeeIds === []) {
            $payload['data'] = $data;

            return $payload;
        }

        $this->prefetchShiftWindows($employeeIds);

        $localRequests = $this->loadLocalRequestsMap($employeeIds, $startDate, $endDate, $sectorId);

        $todayStr = now()->toDateString();

        foreach ($data['employees'] as &$employee) {
            $eid = (int) ($employee['employeeId'] ?? 0);
            if ($eid <= 0 || ! isset($employee['dailyRows']) || ! is_array($employee['dailyRows'])) {
                continue;
            }

            $joiningDateStr = null;
            if (! empty($employee['joiningDate'])) {
                try {
                    $joiningDateStr = Carbon::parse((string) $employee['joiningDate'])->toDateString();
                } catch (\Throwable) {
                    $joiningDateStr = null;
                }
            }

            $totalWorking = 0;
            $totalDynamicLate = 0;
            $lateDayCount = 0;
            $holidayCount = 0;
            $leaveCount = 0;
            $presentCount = 0;
            $absentCount = 0;
            $nonWorkingCount = 0;
            $lateFromFallback = false;

            $shift = $this->shiftWindowFor($eid);
            $employee['shift'] = $shift;

            foreach ($employee['dailyRows'] as &$row) {
                $day = (string) ($row['date'] ?? '');
                $local = $localRequests[$eid][$day] ?? null;
                if ($local !== null) {
                    $row = $this->mergeDailyRow($row, $local);
                }

                $row = $this->normalizeEmptyPresent($row);

                $inCarbon = isset($row['inTime']) && $row['inTime'] !== null
                    ? Carbon::parse($row['inTime'])
                    : null;
                $shiftLate = $this->computeShiftLateMinutes($inCarbon, $day, $eid, $officeStart, $toleranceMinutes);
                $dynamicLate = $shiftLate['minutes'];
                $row['dynamicLateMinutes'] = $dynamicLate;
                $row['lateFromFallback'] = $shiftLate['fromFallback'];
                $lateFromFallback = $lateFromFallback || $shiftLate['fromFallback'];

                $workMinutes = (int) ($row['workMinutes'] ?? 0);
                $storedLate = (int) ($row['lateMinutes'] ?? 0);
                $typeLower = strtolower(trim((string) ($row['attendanceType'] ?? '')));
                $isHolidayRow = $typeLower === 'holiday';

                $totalWorking += $workMinutes;
                $totalDynamicLate += $dynamicLate;
                if (! $isHolidayRow && ($dynamicLate > 0 || $storedLate > 0)) {
                    $lateDayCount++;
                }

                $isWeekend = in_array(Carbon::parse($day)->dayOfWeekIso, [5, 6], true);
                $isFuture = $day > $todayStr;
                $beforeJoining = $joiningDateStr !== null && $day < $joiningDateStr;
                $isNonWorking = $isWeekend || $isFuture || $beforeJoining;

                $category = $this->categorizeDayForCounts($row, $isNonWorking);
                if ($category === 'holiday') {
                    $holidayCount++;
                } elseif ($category === 'leave') {
                    $leaveCount++;
                } elseif ($category === 'present') {
                    $presentCount++;
                } elseif ($category === 'nonworking') {
                    $nonWorkingCount++;
                } else {
                    $absentCount++;
                }
            }
            unset($row);

            $employee['summary'] = [
                'totalWorkingMinutes' => $totalWorking,
                'lateCount' => $lateDayCount,
                'totalDynamicLateMinutes' => $totalDynamicLate,
                'lateFromFallback' => $lateFromFallback,
                'daysInRange' => $dayCount,
                'totalWorkingDays' => max(0, $dayCount - $holidayCount - $nonWorkingCount),
                'presentCount' => $presentCount,
                'leaveCount' => $leaveCount,
                'holidayCount' => $holidayCount,
                'absentCount' => $absentCount,
                'nonWorkingCount' => $nonWorkingCount,
            ];
        }
        unset($employee);

        $data = $this->updatePaginationMeta($data, $addedEmployees);

        $payload['data'] = $data;

        return $payload;
    }

    /**
     * Find employee IDs that have local AttendanceRequest rows for the range,
     * excluding rejected requests.
     *
     * @param  array<int>|null  $employeeIdFilter
     * @return array<int>
     */
    private function findLocalEmployeeIds(string $startDate, string $endDate, ?int $sectorId, ?array $employeeIdFilter = null): array
    {
        $q = AttendanceRequest::query()
            ->select('employee_id')
            ->whereDate('request_date', '>=', $startDate)
            ->whereDate('request_date', '<=', $endDate)
            ->whereRaw('LOWER(status) != ?', ['rejected']);

        if ($sectorId !== null) {
            $q->where('sector_id', $sectorId);
        }

        if ($employeeIdFilter !== null && $employeeIdFilter !== []) {
            $q->whereIn('employee_id', $employeeIdFilter);
        }

        return $q->distinct()
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Parse and normalize the optional employee_ids filter from the request.
     *
     * @return array<int>|null
     */
    private function parseEmployeeIdFilter(Request $request): ?array
    {
        if (! $request->filled('employee_ids')) {
            return null;
        }

        $raw = $request->input('employee_ids');

        if (is_array($raw)) {
            $ids = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $ids = explode(',', $raw);
        } else {
            return null;
        }

        return array_values(array_unique(
            array_filter(
                array_map('intval', $ids),
                fn ($id) => $id > 0
            )
        ));
    }

    /**
     * Resolve the ERP token to use for employee profile enrichment.
     */
    private function resolveErpToken(Request $request): ?string
    {
        $token = $request->bearerToken();
        if (is_string($token) && trim($token) !== '') {
            return trim($token);
        }

        $serviceToken = (string) config('erp.token');

        return $serviceToken !== '' ? $serviceToken : null;
    }

    /**
     * Build placeholder employee rows for IDs that are missing from the ERP payload.
     *
     * @param  array<int>  $employeeIds
     * @return array<int, array<string, mixed>>
     */
    private function buildPlaceholderEmployees(array $employeeIds, string $startDate, string $endDate, ?int $sectorId, int $dayCount, ?string $erpToken): array
    {
        $lookups = collect($employeeIds)
            ->map(fn ($id) => ['id' => $id, 'sector_id' => $sectorId ?? 0])
            ->values()
            ->all();

        $profiles = $this->erpApi->lookupEmployeeProfilesByIds($erpToken, $lookups);

        $dailyRows = [];
        foreach (CarbonPeriod::create($startDate, $endDate) as $date) {
            $dailyRows[] = [
                'date' => $date->format('Y-m-d'),
                'inTime' => null,
                'outTime' => null,
                'workMinutes' => 0,
                'lateMinutes' => 0,
                'dynamicLateMinutes' => 0,
                'attendanceType' => 'absent',
            ];
        }

        $employees = [];
        foreach ($employeeIds as $eid) {
            $profile = $profiles[$eid] ?? [];
            $employees[] = [
                'employeeId' => $eid,
                'employeeName' => $profile['name'] ?? ('Employee #'.$eid),
                'designationName' => $profile['designation'] ?? null,
                'joiningDate' => $profile['joiningDate'] ?? null,
                'summary' => [
                    'totalWorkingMinutes' => 0,
                    'lateCount' => 0,
                    'totalDynamicLateMinutes' => 0,
                    'daysInRange' => $dayCount,
                    'totalWorkingDays' => $dayCount,
                    'presentCount' => 0,
                    'leaveCount' => 0,
                    'holidayCount' => 0,
                    'absentCount' => $dayCount,
                ],
                'dailyRows' => $dailyRows,
                'shift' => $this->shiftWindowFor($eid),
            ];
        }

        return $employees;
    }

    /**
     * @param  array<int>  $employeeIds
     * @return array<int, array<string, object>>
     */
    private function loadLocalRequestsMap(array $employeeIds, string $startDate, string $endDate, ?int $sectorId): array
    {
        $q = AttendanceRequest::query()
            ->whereIn('employee_id', $employeeIds)
            // whereDate, not whereBetween: `request_date` is stored as a datetime
            // string by the framework's date cast, so string bounds miss the rows.
            ->whereDate('request_date', '>=', $startDate)
            ->whereDate('request_date', '<=', $endDate)
            ->whereRaw('LOWER(status) != ?', ['rejected']);

        if ($sectorId !== null) {
            $q->where('sector_id', $sectorId);
        }

        $rows = $q->orderByDesc('id')->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $gpsAccuracy = $this->loadNearbyGpsAccuracy($rows);

        $map = [];
        foreach ($rows as $row) {
            $eid = (int) $row->employee_id;
            $day = Carbon::parse($row->request_date)->format('Y-m-d');
            if (isset($map[$eid][$day])) {
                continue;
            }

            $map[$eid][$day] = (object) [
                'requestedInTime' => $row->requested_in_time,
                'requestedOutTime' => $row->requested_out_time,
                'lateMinutes' => (int) ($row->late_minutes ?? 0),
                'outsideWindow' => (bool) ($row->outside_window ?? false),
                'timeSource' => $row->time_source,
                'lat' => $row->lat,
                'lng' => $row->lng,
                'address' => $row->address,
                'deviceType' => $row->device_type,
                'deviceIdentifier' => $row->device_identifier,
                // A terminal punch carries no GPS of its own; the nearest captured
                // ping is attached so reviewers can see how precise it was.
                'gpsAccuracyMeters' => $gpsAccuracy[$eid.'|'.$day] ?? null,
            ];
        }

        return $map;
    }

    /**
     * Accuracy of the closest ping on the punch day, for requests without their
     * own coordinates (mirrors the mobile attendance contract).
     *
     * @param  Collection<int, AttendanceRequest>  $rows
     * @return array<string, float>
     */
    private function loadNearbyGpsAccuracy(Collection $rows): array
    {
        $neededByEmployee = [];
        $windowStart = null;
        $windowEnd = null;

        foreach ($rows as $row) {
            if ($row->lat !== null && $row->lng !== null) {
                continue;
            }
            if ($row->requested_in_time === null) {
                continue;
            }

            $employeeId = (int) $row->employee_id;
            if ($employeeId <= 0) {
                continue;
            }

            try {
                $punch = Carbon::parse($row->requested_in_time);
            } catch (\Throwable) {
                continue;
            }

            $day = Carbon::parse($row->request_date)->format('Y-m-d');
            $neededByEmployee[$employeeId][$day] = $punch;

            $from = $punch->copy()->subMinutes(self::GPS_MATCH_WINDOW_MINUTES);
            $to = $punch->copy()->addMinutes(self::GPS_MATCH_WINDOW_MINUTES);
            if ($windowStart === null || $from->lt($windowStart)) {
                $windowStart = $from;
            }
            if ($windowEnd === null || $to->gt($windowEnd)) {
                $windowEnd = $to;
            }
        }

        if ($neededByEmployee === [] || $windowStart === null || $windowEnd === null) {
            return [];
        }

        $bestByKey = [];
        $scanned = 0;
        $truncated = false;

        $pings = DB::table('mobile_location_pings')
            ->select(['employee_id', 'captured_at', 'accuracy_m'])
            ->whereIn('employee_id', array_keys($neededByEmployee))
            ->whereNotNull('captured_at')
            ->whereNotNull('accuracy_m')
            ->whereBetween('captured_at', [$windowStart, $windowEnd])
            ->orderBy('id')
            ->cursor();

        foreach ($pings as $ping) {
            if (++$scanned > self::MAX_GPS_PING_SCAN) {
                $truncated = true;
                break;
            }

            $employeeId = (int) ($ping->employee_id ?? 0);
            if (! isset($neededByEmployee[$employeeId])) {
                continue;
            }

            try {
                $captured = Carbon::parse($ping->captured_at);
            } catch (\Throwable) {
                continue;
            }

            $day = $captured->format('Y-m-d');
            $punch = $neededByEmployee[$employeeId][$day] ?? null;
            if ($punch === null) {
                continue;
            }

            $diff = abs($captured->diffInSeconds($punch));
            if ($diff > self::GPS_MATCH_WINDOW_MINUTES * 60) {
                continue;
            }

            $key = $employeeId.'|'.$day;
            if (! isset($bestByKey[$key]) || $diff < $bestByKey[$key]['diff']) {
                $bestByKey[$key] = [
                    'diff' => $diff,
                    'accuracy' => (float) $ping->accuracy_m,
                ];
            }
        }

        if ($truncated) {
            Log::warning('GPS accuracy ping scan truncated', [
                'scanned' => $scanned,
                'employees' => count($neededByEmployee),
            ]);
        }

        $accuracy = [];
        foreach ($bestByKey as $key => $best) {
            $accuracy[$key] = $best['accuracy'];
        }

        return $accuracy;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function updatePaginationMeta(array $data, int $addedEmployees = 0): array
    {
        if (! isset($data['employees']) || ! is_array($data['employees'])) {
            return $data;
        }

        if (! isset($data['meta']) || ! is_array($data['meta'])) {
            return $data;
        }

        $pageCount = count($data['employees']);
        $total = (int) ($data['meta']['total'] ?? $pageCount);
        if ($addedEmployees > 0) {
            $total += $addedEmployees;
        }
        $total = max($total, $pageCount);

        $perPage = (int) ($data['meta']['per_page'] ?? 100);
        if ($perPage < 1) {
            $perPage = 100;
        }

        $existingLastPage = (int) ($data['meta']['last_page'] ?? 1);
        $lastPage = max($existingLastPage, $total === 0 ? 1 : (int) max(1, (int) ceil($total / $perPage)));
        $page = max(1, min((int) ($data['meta']['page'] ?? 1), $lastPage));

        $data['meta']['total'] = $total;
        $data['meta']['last_page'] = $lastPage;
        $data['meta']['page'] = $page;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function mergeDailyRow(array $row, object $requestRow): array
    {
        $inTime = $row['inTime'] ?? null;
        $outTime = $row['outTime'] ?? null;
        $workMinutes = (int) ($row['workMinutes'] ?? 0);

        $rin = $requestRow->requestedInTime ? Carbon::parse($requestRow->requestedInTime) : null;
        $rout = $requestRow->requestedOutTime ? Carbon::parse($requestRow->requestedOutTime) : null;

        if ($inTime === null && $rin !== null) {
            $inTime = $rin->format('Y-m-d H:i:s');
        }
        if ($outTime === null && $rout !== null) {
            $outTime = $rout->format('Y-m-d H:i:s');
        }

        if ($workMinutes <= 0 && $inTime && $outTime) {
            $inCarbon = Carbon::parse($inTime);
            $outCarbon = Carbon::parse($outTime);
            if ($outCarbon->greaterThan($inCarbon)) {
                $workMinutes = $inCarbon->diffInMinutes($outCarbon);
            }
        }

        $row['inTime'] = $inTime;
        $row['outTime'] = $outTime;
        $row['workMinutes'] = $workMinutes;

        // Overlay-only fields the ERP daily row does not know about: the local
        // punch keeps its lateness, provenance and (for app punches) its GPS.
        $row['lateMinutes'] = max((int) ($row['lateMinutes'] ?? 0), (int) ($requestRow->lateMinutes ?? 0));
        $row['outsideWindow'] = (bool) (($row['outsideWindow'] ?? false) || ($requestRow->outsideWindow ?? false));
        $row['timeSource'] = $row['timeSource'] ?? $requestRow->timeSource;
        $row['gpsAccuracyMeters'] = $row['gpsAccuracyMeters'] ?? $requestRow->gpsAccuracyMeters;
        $row['device_type'] = $row['device_type'] ?? $requestRow->deviceType;
        $row['device_identifier'] = $row['device_identifier'] ?? $requestRow->deviceIdentifier;

        // Directional device provenance consumed by the HRM team-attendance
        // table (PunchMeta / "No ZKTeco punch"). HRM's own request row is the
        // only other source, so fill these from the local request when it
        // supplied the punch time and the row has none yet.
        if ($rin !== null) {
            $row['inDeviceType'] = $row['inDeviceType'] ?? $requestRow->deviceType;
            $row['inDeviceIdentifier'] = $row['inDeviceIdentifier'] ?? $requestRow->deviceIdentifier;
        }
        if ($rout !== null) {
            $row['outDeviceType'] = $row['outDeviceType'] ?? $requestRow->deviceType;
            $row['outDeviceIdentifier'] = $row['outDeviceIdentifier'] ?? $requestRow->deviceIdentifier;
        }

        if (filled($requestRow->lat) && filled($requestRow->lng)) {
            $row['inLat'] = $row['inLat'] ?? $requestRow->lat;
            $row['inLng'] = $row['inLng'] ?? $requestRow->lng;
            $row['inAddress'] = $row['inAddress'] ?? $requestRow->address;
        }

        if ($inTime || $outTime) {
            $typeLower = strtolower(trim((string) ($row['attendanceType'] ?? '')));
            if ($typeLower === '' || $typeLower === 'absent') {
                $row['attendanceType'] = 'present';
            }
        }

        return $row;
    }

    /**
     * HR dual-write stores Present with null punches. Team Attendance is punch-truth:
     * Present without in/out and workMinutes<=0 becomes absent. Holiday/Leave unchanged.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function normalizeEmptyPresent(array $row): array
    {
        $typeLower = strtolower(trim((string) ($row['attendanceType'] ?? '')));
        if ($typeLower !== 'present' && $typeLower !== 'p') {
            return $row;
        }

        $inTime = $this->blankToNull($row['inTime'] ?? null);
        $outTime = $this->blankToNull($row['outTime'] ?? null);
        $workMinutes = (int) ($row['workMinutes'] ?? 0);

        if ($inTime === null && $outTime === null && $workMinutes <= 0) {
            $row['attendanceType'] = 'absent';
        }

        return $row;
    }

    private function blankToNull(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value) && trim($value) === '') {
            return null;
        }

        return $value;
    }

    private function dayCountInRange(string $startDate, string $endDate): int
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();
        if ($start->gt($end)) {
            return 0;
        }

        return iterator_count(CarbonPeriod::create($start->toDateString(), $end->toDateString()));
    }

    public function computeDynamicLateMinutes(?Carbon $inTime, string $dayStr, string $officeStartHi, int $toleranceMinutes): int
    {
        if ($inTime === null) {
            return 0;
        }

        $officeStartHi = trim($officeStartHi);
        if ($officeStartHi === '') {
            return 0;
        }

        try {
            $deadline = Carbon::parse($dayStr.' '.$officeStartHi)->addMinutes(max(0, $toleranceMinutes));
        } catch (\Throwable $e) {
            return 0;
        }

        $in = $inTime->copy()->timezone(config('app.timezone'));

        if ($in->lte($deadline)) {
            return 0;
        }

        return (int) $deadline->diffInMinutes($in);
    }

    /**
     * Lateness against the employee's own HRM shift (start + grace).
     *
     * The 09:00/15 defaults are only a last resort for when HRM cannot answer;
     * `fromFallback` travels with the payload so the UI can say so instead of
     * presenting a guessed deadline as the real one.
     *
     * @return array{minutes: int, fromFallback: bool}
     */
    public function computeShiftLateMinutes(
        ?Carbon $inTime,
        string $dayStr,
        int $employeeId,
        string $fallbackOfficeStartHi,
        int $fallbackToleranceMinutes,
    ): array {
        if ($inTime === null) {
            return ['minutes' => 0, 'fromFallback' => false];
        }

        $shift = $this->shiftWindowFor($employeeId);
        $startHi = trim((string) ($shift['start_time'] ?? ''));

        if ($shift === null || $startHi === '') {
            return [
                'minutes' => $this->computeDynamicLateMinutes($inTime, $dayStr, $fallbackOfficeStartHi, $fallbackToleranceMinutes),
                'fromFallback' => true,
            ];
        }

        return [
            'minutes' => $this->computeDynamicLateMinutes($inTime, $dayStr, $startHi, (int) $shift['grace_minutes']),
            'fromFallback' => false,
        ];
    }

    /**
     * Fetch every page employee's shift in one bulk ERP call. Without this the
     * grid fans out one `employee-shift-window` request per employee (each with
     * its own 5s ui timeout) after the 15s grid proxy — the response then dies
     * at the browser/proxy long before it renders. Ids HRM did not return stay
     * absent and fall back to the office-start defaults, marked via
     * `fromFallback`.
     *
     * @param  array<int>  $employeeIds
     */
    private function prefetchShiftWindows(array $employeeIds): void
    {
        $pending = [];
        foreach ($employeeIds as $employeeId) {
            $employeeId = (int) $employeeId;
            if ($employeeId > 0 && ! isset($this->shiftWindowsAttempted[$employeeId])) {
                $pending[] = $employeeId;
            }
        }

        if ($pending === []) {
            return;
        }

        foreach ($pending as $employeeId) {
            $this->shiftWindowsAttempted[$employeeId] = true;
        }

        if (! $this->erpApi->isEnabled()) {
            foreach ($pending as $employeeId) {
                $this->shiftWindows[$employeeId] ??= null;
            }

            return;
        }

        $bulk = [];
        foreach (array_chunk($pending, 500) as $chunk) {
            try {
                $chunkResult = $this->erpApi->employeeShiftWindowsBulk($chunk);
            } catch (\Throwable $e) {
                $chunkResult = [];
            }

            if (is_array($chunkResult)) {
                $bulk = array_replace($bulk, $chunkResult);
            }
        }

        foreach ($pending as $employeeId) {
            $entry = $bulk[$employeeId] ?? null;
            $shift = is_array($entry['shift'] ?? null) ? $entry['shift'] : null;

            $this->shiftWindows[$employeeId] = $shift === null ? null : [
                'name' => $shift['name'] ?? null,
                'start_time' => $shift['start_time'] ?? null,
                'end_time' => $shift['end_time'] ?? null,
                'grace_minutes' => max(0, (int) ($entry['grace_minutes'] ?? 0)),
            ];
        }
    }

    /**
     * Shift of one PIN, memoized for this request: the grid asks per day row.
     * After prefetchShiftWindows() this is a pure lookup — no ERP call here.
     *
     * @return array{name: string|null, start_time: string|null, end_time: string|null, grace_minutes: int}|null
     */
    private function shiftWindowFor(int $employeeId): ?array
    {
        if ($employeeId <= 0) {
            return null;
        }

        if (array_key_exists($employeeId, $this->shiftWindows)) {
            return $this->shiftWindows[$employeeId];
        }

        $this->prefetchShiftWindows([$employeeId]);

        return $this->shiftWindows[$employeeId] ?? null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function categorizeDayForCounts(array $row, bool $isNonWorking = false): string
    {
        $workMins = (int) ($row['workMinutes'] ?? 0);
        $hasPunch = ($row['inTime'] ?? null) !== null
            || ($row['outTime'] ?? null) !== null
            || $workMins > 0;
        if ($hasPunch) {
            return 'present';
        }

        $typeLower = strtolower(trim((string) ($row['attendanceType'] ?? '')));
        if ($typeLower === 'holiday') {
            return 'holiday';
        }
        if ($typeLower === 'leave') {
            return 'leave';
        }

        return $isNonWorking ? 'nonworking' : 'absent';
    }
}