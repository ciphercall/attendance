<?php

namespace App\Services\Reports;

use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Services\Erp\ErpLocalMasterDataReader;
use App\Services\Geo\AddressNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AttendanceReportQuery
{
    public function __construct(private ErpLocalMasterDataReader $localMaster) {}

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     sector_id?: int,
     *     employee_id?: int,
     *     status?: string,
     *     device_type?: string
     * }  $filters
     * @return array{
     *     kpis: array<string, int|float>,
     *     daily: array{labels: array<int, string>, values: array<int, int>},
     *     device_breakdown: array{labels: array<int, string>, values: array<int, int>},
     *     rows: Collection<int, array<string, mixed>>
     * }
     */
    public function build(array $filters): array
    {
        $base = $this->filteredQuery($filters);
        $rows = (clone $base)
            ->orderByDesc('request_date')
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        $pins = $rows->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $profiles = $this->localMaster->profilesByPins($pins);
        $sectorIds = $rows->pluck('sector_id')->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        $sectors = $this->localMaster->sectorsByIds($sectorIds);
        $normalizer = app(AddressNormalizer::class);

        $enriched = $rows->map(function (AttendanceRequest $row) use ($profiles, $sectors, $normalizer) {
            $pin = (int) $row->employee_id;
            $profile = $profiles[$pin] ?? null;
            $sectorId = $row->sector_id ? (int) $row->sector_id : 0;
            $sector = $sectorId > 0 ? ($sectors[$sectorId] ?? null) : null;

            return [
                'id' => (int) $row->id,
                'employee_id' => $pin,
                'employee_name' => $profile['name'] ?? "Employee #{$pin}",
                'sector_id' => $sectorId > 0 ? $sectorId : null,
                'sector_name' => $sectorId > 0
                    ? ($sector['name'] ?? '—')
                    : '—',
                'sector_code' => $sector['sector_code'] ?? null,
                'request_date' => optional($row->request_date)->toDateString(),
                'in_time' => optional($row->requested_in_time)?->format('H:i'),
                'out_time' => optional($row->requested_out_time)?->format('H:i'),
                'status' => (string) ($row->status ?? '—'),
                'device_type' => (string) ($row->device_type ?? '—'),
                'device_identifier' => (string) ($row->device_identifier ?? '—'),
                'face_verified' => (bool) $row->face_verified,
                'address' => (string) ($row->address ?? ''),
                // Cleaned, display-only copy: the raw column stays untouched so
                // the device payload can still be audited.
                'address_display' => $normalizer->clean($row->address),
                'lat' => $row->lat,
                'lng' => $row->lng,
                'coords' => $normalizer->formatCoords($row->lat, $row->lng),
            ];
        });

        $total = (clone $base)->count();
        $approved = (clone $base)->where('status', 'approved')->count();
        $pending = (clone $base)->where('status', 'pending')->count();
        $rejected = (clone $base)->where('status', 'rejected')->count();
        $android = (clone $base)->where('device_type', 'android')->count();
        $zkteco = (clone $base)->where('device_type', 'zkteco')->count();
        $hikvision = (clone $base)->where('device_type', 'hikvision')->count();
        $mixed = (clone $base)->where('device_type', 'mixed')->count();
        $faceVerified = (clone $base)->where('face_verified', true)->count();
        $withPunch = (clone $base)->whereNotNull('requested_in_time')->count();

        $dailyMap = (clone $base)
            ->selectRaw('DATE(request_date) as day, count(*) as total')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('total', 'day')
            ->all();

        $deviceMap = (clone $base)
            ->selectRaw("coalesce(nullif(trim(device_type), ''), 'unknown') as dtype, count(*) as total")
            ->groupBy('dtype')
            ->pluck('total', 'dtype')
            ->all();

        return [
            'kpis' => [
                'total' => $total,
                'with_punch' => $withPunch,
                'approved' => $approved,
                'pending' => $pending,
                'rejected' => $rejected,
                'android' => $android,
                'zkteco' => $zkteco,
                'hikvision' => $hikvision,
                'mixed' => $mixed,
                'face_verified_pct' => $total > 0 ? round(($faceVerified / $total) * 100, 1) : 0.0,
            ],
            'daily' => [
                'labels' => array_map(fn ($day) => (string) $day, array_keys($dailyMap)),
                'values' => array_map('intval', array_values($dailyMap)),
            ],
            'device_breakdown' => [
                'labels' => array_map('strval', array_keys($deviceMap)),
                'values' => array_map('intval', array_values($deviceMap)),
            ],
            'rows' => $enriched,
        ];
    }

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     sector_id?: int,
     *     employee_id?: int,
     *     status?: string,
     *     device_type?: string
     * }  $filters
     */
    public function filteredQuery(array $filters): Builder
    {
        $from = $this->parseDate($filters['date_from'] ?? null) ?? Carbon::now()->subDays(13)->toDateString();
        $to = $this->parseDate($filters['date_to'] ?? null) ?? Carbon::now()->toDateString();

        $query = AttendanceRequest::query()
            ->whereDate('request_date', '>=', $from)
            ->whereDate('request_date', '<=', $to);

        $sectorId = (int) ($filters['sector_id'] ?? 0);
        if ($sectorId > 0) {
            // Sector membership is the employee's, matching Team Attendance. The
            // row's device_sector_id only records where the punch happened.
            $query->whereIn(
                'employee_id',
                ErpEmployee::query()->where('sector_id', $sectorId)->select('erp_employee_id')
            );
        }

        $employeeId = (int) ($filters['employee_id'] ?? 0);
        if ($employeeId > 0) {
            $query->where('employee_id', $employeeId);
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $deviceType = trim((string) ($filters['device_type'] ?? ''));
        if ($deviceType !== '' && $deviceType !== 'all') {
            $query->where('device_type', $deviceType);
        }

        return $query;
    }

    private function parseDate(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
