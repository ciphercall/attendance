<?php

namespace App\Services\Attendance;

use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Models\ErpSector;
use App\Models\MobileLocationPing;
use App\Services\Erp\ErpApiClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class SectorAttendanceService
{
    private const CHECK_IN_ICON = 'login';

    private const CHECK_IN_ICON_COLOR = '#16a34a';

    private const CHECK_OUT_ICON = 'logout';

    private const CHECK_OUT_ICON_COLOR = '#dc2626';

    private const REQUEST_TYPE_LABELS = [
        'self_punch' => 'Self Punch',
        'zkteco_daily_span' => 'ZKTeco Machine',
        'hikvision_daily_span' => 'Hikvision Machine',
        'manual_attendance' => 'Manual',
        'punch_correction' => 'Punch Correction',
    ];

    private const GPS_MATCH_WINDOW_MINUTES = 120;

    public function __construct(private ErpApiClient $erpApi)
    {
    }

    /**
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function getSectorAttendance(int $sectorId, string $startDate, string $endDate, bool $includeGps = true): array
    {
        $sectorName = ErpSector::query()->where('id', $sectorId)->value('name');

        $employees = ErpEmployee::query()
            ->where('sector_id', $sectorId)
            ->orderBy('name')
            ->get();

        $employeeIds = $employees->pluck('erp_employee_id')->map(fn ($id) => (int) $id)->all();

        $rowsByEmployee = collect();
        if ($employeeIds !== []) {
            $rowsByEmployee = AttendanceRequest::query()
                ->whereIn('employee_id', $employeeIds)
                // whereDate, not whereBetween: `request_date` is stored as a
                // datetime string by the framework's date cast, so string bounds
                // miss the rows (same trap TeamAttendanceDetailsAggregator notes).
                ->whereDate('request_date', '>=', $startDate)
                ->whereDate('request_date', '<=', $endDate)
                ->orderBy('request_date')
                ->get()
                ->groupBy('employee_id');
        }

        // The Android app writes its punches to HRM, not to this database, so the
        // local table alone can never show a mobile check-in. The ERP read is
        // fail-soft and cached; an unreachable HRM leaves terminal punches intact.
        $punchMap = $this->erpApi->fetchMobileAttendanceRequests(
            null,
            $employeeIds,
            $startDate,
            $endDate,
            $sectorId
        );

        $pingsByEmployeeDate = $this->loadLocationPings(
            $this->pingCandidateEmployeeIds($rowsByEmployee, $punchMap),
            $startDate,
            $endDate
        );

        $totalRecords = 0;

        $data = $employees->map(function (ErpEmployee $employee) use ($sectorId, $sectorName, $rowsByEmployee, $pingsByEmployeeDate, $punchMap, $includeGps, &$totalRecords) {
            $employeeId = (int) $employee->erp_employee_id;
            $rows = $rowsByEmployee->get($employeeId, collect());
            $erpDays = $punchMap[(string) $employeeId] ?? [];

            $attendance = [];

            foreach ($rows as $row) {
                $date = $row->request_date?->format('Y-m-d');
                $erpRow = $date !== null ? ($erpDays[$date] ?? null) : null;
                $attendance[] = $this->buildLocalEntry($row, $employeeId, $date, $erpRow, $pingsByEmployeeDate, $includeGps);
            }

            // Days that exist only in HRM (a mobile punch with no terminal hit
            // and no local row) are appended, so the grid is the union of both
            // stores rather than whichever one happens to have the row.
            $localDates = $rows->map(fn ($row) => $row->request_date?->format('Y-m-d'))->filter()->all();
            foreach ($erpDays as $date => $erpRow) {
                if (in_array($date, $localDates, true)) {
                    continue;
                }

                $attendance[] = $this->buildErpEntry((string) $date, $erpRow, $includeGps, $employeeId, $pingsByEmployeeDate);
            }

            usort($attendance, fn ($a, $b) => strcmp((string) ($a['date'] ?? ''), (string) ($b['date'] ?? '')));

            $totalRecords += count($attendance);

            return [
                'employee_id' => $employeeId,
                'emp_id' => $employee->emp_id,
                'pin' => $employee->pin,
                'name' => $employee->name,
                'designation_name' => $employee->designation_name,
                'department_name' => $employee->department_name,
                'sector_id' => $sectorId,
                'sector_name' => $sectorName,
                'attendance' => $attendance,
            ];
        })->values()->all();

        return [
            'data' => $data,
            'meta' => [
                'sector_id' => $sectorId,
                'sector_name' => $sectorName,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'total_employees' => $employees->count(),
                'total_records' => $totalRecords,
            ],
        ];
    }

    /**
     * A row that exists here: the terminal owns check-in/check-out, and an HRM
     * punch only fills the side this row does not have.
     *
     * @param  array<string, mixed>|null  $erpRow
     * @return array<string, mixed>
     */
    private function buildLocalEntry(
        AttendanceRequest $row,
        int $employeeId,
        ?string $date,
        ?array $erpRow,
        Collection $pingsByEmployeeDate,
        bool $includeGps
    ): array {
        $requestType = (string) ($row->request_type ?: 'self_punch');

        $checkIn = $this->buildPunch(
            $row->requested_in_time,
            $row,
            $this->nearestPing($pingsByEmployeeDate, $employeeId, $date, $row->requested_in_time),
            'check_in',
            $includeGps
        );
        $checkOut = $this->buildPunch(
            $row->requested_out_time,
            $row,
            $this->nearestPing($pingsByEmployeeDate, $employeeId, $date, $row->requested_out_time),
            'check_out',
            $includeGps
        );

        if ($checkIn === null && filled($erpRow['inTime'] ?? null)) {
            $checkIn = $this->buildPunchFromErp(
                (string) $erpRow['inTime'],
                'check_in',
                $erpRow,
                $includeGps,
                $this->nearestPing($pingsByEmployeeDate, $employeeId, $date, $this->parseErpTime($erpRow['inTime']))
            );
            $requestType = (string) ($erpRow['requestType'] ?? $requestType);
        }

        if ($checkOut === null && filled($erpRow['outTime'] ?? null)) {
            $checkOut = $this->buildPunchFromErp(
                (string) $erpRow['outTime'],
                'check_out',
                $erpRow,
                $includeGps,
                $this->nearestPing($pingsByEmployeeDate, $employeeId, $date, $this->parseErpTime($erpRow['outTime']))
            );
            $requestType = (string) ($erpRow['requestType'] ?? $requestType);
        }

        return [
            'date' => $date,
            'attendance_type' => 'present',
            'request_type' => $requestType,
            'request_type_label' => self::REQUEST_TYPE_LABELS[$requestType] ?? 'Self Punch',
            'device_type' => $row->device_type ?? ($erpRow['deviceType'] ?? null),
            'device_identifier' => $row->device_identifier ?? ($erpRow['deviceIdentifier'] ?? null),
            'face_verified' => $row->face_verified,
            'status' => $row->status,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
        ];
    }

    /**
     * A day HRM knows about and this database does not: a pure mobile punch.
     *
     * @param  array<string, mixed>  $erpRow
     * @param  Collection<string, Collection<int, MobileLocationPing>>  $pingsByEmployeeDate
     * @return array<string, mixed>
     */
    private function buildErpEntry(string $date, array $erpRow, bool $includeGps, ?int $employeeId = null, ?Collection $pingsByEmployeeDate = null): array
    {
        $requestType = (string) ($erpRow['requestType'] ?? 'self_punch');

        $checkInPing = $this->nearestPing(
            $pingsByEmployeeDate ?? collect(),
            (int) $employeeId,
            $date,
            $this->parseErpTime($erpRow['inTime'] ?? null)
        );
        $checkOutPing = $this->nearestPing(
            $pingsByEmployeeDate ?? collect(),
            (int) $employeeId,
            $date,
            $this->parseErpTime($erpRow['outTime'] ?? null)
        );

        return [
            'date' => $date,
            'attendance_type' => 'present',
            'request_type' => $requestType,
            'request_type_label' => self::REQUEST_TYPE_LABELS[$requestType] ?? 'Self Punch',
            'device_type' => $erpRow['deviceType'] ?? 'android',
            'device_identifier' => $erpRow['deviceIdentifier'] ?? null,
            'face_verified' => filled($erpRow['inBiometricMethod'] ?? null) || filled($erpRow['outBiometricMethod'] ?? null),
            'status' => $erpRow['status'] ?? 'pending',
            'check_in' => $this->buildPunchFromErp((string) ($erpRow['inTime'] ?? ''), 'check_in', $erpRow, $includeGps, $checkInPing),
            'check_out' => $this->buildPunchFromErp((string) ($erpRow['outTime'] ?? ''), 'check_out', $erpRow, $includeGps, $checkOutPing),
        ];
    }

    /**
     * @param  array<string, mixed>  $erpRow
     * @return array<string, mixed>|null
     */
    private function buildPunchFromErp(
        string $time,
        string $direction,
        array $erpRow,
        bool $includeGps,
        ?MobileLocationPing $ping = null
    ): ?array {
        if (trim($time) === '') {
            return null;
        }

        $isCheckIn = $direction === 'check_in';
        // A mirrored HRM day carries a fix per punch. Older mirrored rows were
        // written without coordinates, so the shared pair and then the nearest
        // captured ping are the fallbacks; without them the grid printed
        // "No GPS" for a punch whose location we do hold.
        $ownLat = $isCheckIn ? ($erpRow['inLat'] ?? null) : ($erpRow['outLat'] ?? null);
        $ownLng = $isCheckIn ? ($erpRow['inLng'] ?? null) : ($erpRow['outLng'] ?? null);
        $ownAddress = $isCheckIn ? ($erpRow['inAddress'] ?? null) : ($erpRow['outAddress'] ?? null);

        $hasOwnGps = filled($ownLat) && filled($ownLng);
        $hasLegacy = filled($erpRow['lat'] ?? null) && filled($erpRow['lng'] ?? null);

        $lat = null;
        $lng = null;
        $address = null;
        $source = null;

        if ($includeGps) {
            if ($hasOwnGps) {
                $lat = (float) $ownLat;
                $lng = (float) $ownLng;
                $address = $ownAddress;
                $source = 'attendance_row';
            } elseif ($hasLegacy) {
                $lat = (float) $erpRow['lat'];
                $lng = (float) $erpRow['lng'];
                $address = $erpRow['address'] ?? null;
                $source = 'attendance_row';
            } elseif ($ping !== null) {
                $lat = (float) $ping->lat;
                $lng = (float) $ping->lng;
                $address = $ping->address;
                $source = 'location_ping';
            }
        }

        return [
            'time' => $time,
            'lat' => $lat,
            'lng' => $lng,
            'address' => $address,
            'icon' => $isCheckIn ? self::CHECK_IN_ICON : self::CHECK_OUT_ICON,
            'icon_color' => $isCheckIn ? self::CHECK_IN_ICON_COLOR : self::CHECK_OUT_ICON_COLOR,
            'attendance_type' => 'present',
            'request_type' => (string) ($erpRow['requestType'] ?? 'self_punch'),
            'gps_source' => $source,
            'gps_captured_at' => $source === 'location_ping' ? $ping?->captured_at?->format('Y-m-d H:i:s') : null,
            'gps_accuracy_m' => $source === 'location_ping' && $ping?->accuracy_m !== null ? (float) $ping->accuracy_m : null,
            'gps_redacted' => ! $includeGps && ($hasOwnGps || $hasLegacy || $ping !== null),
            'source' => 'erp',
        ];
    }

    private function parseErpTime(mixed $value): ?Carbon
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Employees whose punched days may still need a ping lookup: every local row
     * plus every HRM-only day, since a mirrored row can arrive without a fix.
     *
     * @param  Collection<int, AttendanceRequest>  $rowsByEmployee
     * @param  array<string, array<string, mixed>>  $punchMap
     * @return array<int>
     */
    private function pingCandidateEmployeeIds(Collection $rowsByEmployee, array $punchMap): array
    {
        $ids = [];

        foreach ($rowsByEmployee->flatten() as $row) {
            $ids[(int) $row->employee_id] = true;
        }

        foreach (array_keys($punchMap) as $employeeId) {
            $ids[(int) $employeeId] = true;
        }

        return array_keys($ids);
    }

    /**
     * @param  array<int>  $employeeIds
     * @return Collection<string, Collection<int, MobileLocationPing>>
     */
    private function loadLocationPings(array $employeeIds, string $startDate, string $endDate): Collection
    {
        if ($employeeIds === []) {
            return collect();
        }

        return MobileLocationPing::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('captured_at', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            ])
            ->get()
            ->groupBy(fn (MobileLocationPing $ping) => ((int) $ping->employee_id).'|'.($ping->captured_at?->format('Y-m-d') ?? ''));
    }

    private function nearestPing(Collection $pingsByEmployeeDate, int $employeeId, ?string $date, ?Carbon $punchTime): ?MobileLocationPing
    {
        if ($date === null || $punchTime === null) {
            return null;
        }

        $group = $pingsByEmployeeDate->get($employeeId.'|'.$date);
        if ($group === null || $group->isEmpty()) {
            return null;
        }

        $best = null;
        $bestDiff = null;
        foreach ($group as $ping) {
            if ($ping->captured_at === null) {
                continue;
            }
            $diff = abs($ping->captured_at->diffInSeconds($punchTime));
            if ($bestDiff === null || $diff < $bestDiff) {
                $bestDiff = $diff;
                $best = $ping;
            }
        }

        if ($best === null || $bestDiff > self::GPS_MATCH_WINDOW_MINUTES * 60) {
            return null;
        }

        return $best;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildPunch(?Carbon $time, AttendanceRequest $row, ?MobileLocationPing $ping, string $direction, bool $includeGps = true): ?array
    {
        if ($time === null) {
            return null;
        }

        $isCheckIn = $direction === 'check_in';

        // Each punch carries its own fix. The shared pair is the check-in
        // location, so it is only used for a check-out that has none of its own,
        // and the nearest ping is the last resort.
        $ownLat = $isCheckIn
            ? ($row->requested_in_lat ?? null)
            : ($row->requested_out_lat ?? null);
        $ownLng = $isCheckIn
            ? ($row->requested_in_lng ?? null)
            : ($row->requested_out_lng ?? null);
        $ownAddress = $isCheckIn
            ? ($row->requested_in_address ?? null)
            : ($row->requested_out_address ?? null);

        $legacyLat = $row->lat;
        $legacyLng = $row->lng;
        $legacyAddress = $row->address;

        $hasOwnGps = $ownLat !== null && $ownLng !== null;
        $hasLegacy = $legacyLat !== null && $legacyLng !== null;

        $lat = null;
        $lng = null;
        $address = null;
        $source = null;

        if ($includeGps) {
            if ($hasOwnGps) {
                $lat = (float) $ownLat;
                $lng = (float) $ownLng;
                $address = $ownAddress;
                $source = 'attendance_row';
            } elseif ($hasLegacy) {
                $lat = (float) $legacyLat;
                $lng = (float) $legacyLng;
                $address = $legacyAddress;
                $source = 'attendance_row';
            } elseif ($ping !== null) {
                $lat = (float) $ping->lat;
                $lng = (float) $ping->lng;
                $address = $ping->address;
                $source = 'location_ping';
            }
        }

        return [
            'time' => $time->format('Y-m-d H:i:s'),
            'lat' => $lat,
            'lng' => $lng,
            'address' => $address,
            'icon' => $isCheckIn ? self::CHECK_IN_ICON : self::CHECK_OUT_ICON,
            'icon_color' => $isCheckIn ? self::CHECK_IN_ICON_COLOR : self::CHECK_OUT_ICON_COLOR,
            'attendance_type' => 'present',
            'request_type' => (string) ($row->request_type ?: 'self_punch'),
            'gps_source' => $source,
            'gps_captured_at' => $source === 'location_ping' ? $ping?->captured_at?->format('Y-m-d H:i:s') : null,
            'gps_accuracy_m' => $source === 'location_ping' && $ping?->accuracy_m !== null ? (float) $ping->accuracy_m : null,
            'gps_redacted' => ! $includeGps && ($hasOwnGps || $hasLegacy || $ping !== null),
        ];
    }
}
