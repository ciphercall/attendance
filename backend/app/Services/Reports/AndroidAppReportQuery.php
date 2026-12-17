<?php

namespace App\Services\Reports;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Services\Erp\ErpLocalMasterDataReader;
use App\Services\Geo\AddressNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AndroidAppReportQuery
{
    public function __construct(private ErpLocalMasterDataReader $localMaster) {}

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     sector_id?: int,
     *     employee_id?: int,
     *     device_identifier?: string
     * }  $filters
     * @return array{
     *     kpis: array<string, int|float>,
     *     by_hour: array{labels: array<int, string>, values: array<int, int>},
     *     face_trend: array{labels: array<int, string>, values: array<int, float>},
     *     top_devices: array{labels: array<int, string>, values: array<int, int>},
     *     punch_rows: Collection<int, array<string, mixed>>,
     *     devices: Collection<int, array<string, mixed>>
     * }
     */
    public function build(array $filters): array
    {
        $base = $this->filteredAndroidQuery($filters);
        $total = (clone $base)->count();
        $faceVerified = (clone $base)->where('face_verified', true)->count();
        $geoTagged = (clone $base)->whereNotNull('lat')->whereNotNull('lng')->count();
        $uniqueDevices = (clone $base)
            ->whereNotNull('device_identifier')
            ->where('device_identifier', '!=', '')
            ->get(['device_identifier'])
            ->pluck('device_identifier')
            ->unique()
            ->count();

        $pendingDevices = AttendanceDevice::query()
            ->where('device_type', 'android')
            ->where('status', 'pending')
            ->count();

        $hourBuckets = array_fill(0, 24, 0);
        foreach ((clone $base)->whereNotNull('requested_in_time')->get(['requested_in_time']) as $row) {
            $hour = (int) Carbon::parse($row->requested_in_time)->format('G');
            $hourBuckets[$hour]++;
        }

        $faceByDay = [];
        $totalByDay = [];
        foreach ((clone $base)->get(['request_date', 'face_verified']) as $row) {
            $day = optional($row->request_date)->toDateString() ?: 'unknown';
            $totalByDay[$day] = ($totalByDay[$day] ?? 0) + 1;
            if ($row->face_verified) {
                $faceByDay[$day] = ($faceByDay[$day] ?? 0) + 1;
            }
        }
        ksort($totalByDay);
        $faceTrendLabels = array_keys($totalByDay);
        $faceTrendValues = array_map(
            fn (string $day) => ($totalByDay[$day] ?? 0) > 0
                ? round((($faceByDay[$day] ?? 0) / $totalByDay[$day]) * 100, 1)
                : 0.0,
            $faceTrendLabels
        );

        $topDevices = (clone $base)
            ->selectRaw("coalesce(nullif(trim(device_identifier), ''), 'unknown') as device_key, count(*) as total")
            ->groupBy('device_key')
            ->orderByDesc('total')
            ->limit(8)
            ->pluck('total', 'device_key')
            ->all();

        $punchRows = (clone $base)
            ->orderByDesc('request_date')
            ->orderByDesc('id')
            ->limit(300)
            ->get();

        $pins = $punchRows->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $profiles = $this->localMaster->profilesByPins($pins);

        // Punch rows only store the sector id; the label and HRM's portable
        // sector code come from the mirrored sectors in one query.
        $sectorIds = $punchRows->pluck('sector_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $sectors = $this->localMaster->sectorsByIds($sectorIds);
        $normalizer = app(AddressNormalizer::class);

        $enrichedPunches = $punchRows->map(function (AttendanceRequest $row) use ($profiles, $sectors, $normalizer) {
            $pin = (int) $row->employee_id;
            $sectorId = $row->sector_id ? (int) $row->sector_id : 0;
            $sector = $sectorId > 0 ? ($sectors[$sectorId] ?? null) : null;

            return [
                'id' => (int) $row->id,
                'employee_id' => $pin,
                'employee_name' => $profiles[$pin]['name'] ?? "Employee #{$pin}",
                'sector_id' => $sectorId > 0 ? $sectorId : null,
                'sector_name' => $sectorId > 0 ? ($sector['name'] ?? '—') : '—',
                'sector_code' => $sector['sector_code'] ?? null,
                'request_date' => optional($row->request_date)->toDateString(),
                'in_time' => optional($row->requested_in_time)?->format('H:i'),
                'out_time' => optional($row->requested_out_time)?->format('H:i'),
                'device_identifier' => (string) ($row->device_identifier ?? '—'),
                'face_verified' => (bool) $row->face_verified,
                'has_geo' => $row->lat !== null && $row->lng !== null,
                'address' => (string) ($row->address ?? ''),
                // Cleaned, display-only copy: the raw column stays untouched so
                // the device payload can still be audited.
                'address_display' => $normalizer->clean($row->address),
                'coords' => $normalizer->formatCoords($row->lat, $row->lng),
                'status' => (string) ($row->status ?? '—'),
            ];
        });

        $devices = AttendanceDevice::query()
            ->where('device_type', 'android')
            ->orderByDesc('updated_at')
            ->limit(200)
            ->get()
            ->map(function (AttendanceDevice $device) {
                $identifier = (string) ($device->device_identifier ?: $device->device_sn ?: '');
                $lastSeen = $identifier !== ''
                    ? AttendanceRequest::query()
                        ->where('device_type', 'android')
                        ->where('device_identifier', $identifier)
                        ->orderByDesc('request_date')
                        ->value('request_date')
                    : null;

                return [
                    'id' => (int) $device->id,
                    'name' => (string) ($device->device_name ?: 'Android device'),
                    'identifier' => $identifier !== '' ? $identifier : '—',
                    'status' => (string) ($device->status ?? '—'),
                    'sector_id' => $device->sector_id ? (int) $device->sector_id : null,
                    'last_seen' => $lastSeen ? Carbon::parse($lastSeen)->toDateString() : '—',
                ];
            });

        return [
            'kpis' => [
                'android_punches' => $total,
                'unique_devices' => $uniqueDevices,
                'face_verified_pct' => $total > 0 ? round(($faceVerified / $total) * 100, 1) : 0.0,
                'geo_tagged_pct' => $total > 0 ? round(($geoTagged / $total) * 100, 1) : 0.0,
                'pending_devices' => $pendingDevices,
            ],
            'by_hour' => [
                'labels' => array_map(fn (int $h) => sprintf('%02d:00', $h), range(0, 23)),
                'values' => array_values($hourBuckets),
            ],
            'face_trend' => [
                'labels' => $faceTrendLabels,
                'values' => $faceTrendValues,
            ],
            'top_devices' => [
                'labels' => array_map('strval', array_keys($topDevices)),
                'values' => array_map('intval', array_values($topDevices)),
            ],
            'punch_rows' => $enrichedPunches,
            'devices' => $devices,
        ];
    }

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     sector_id?: int,
     *     employee_id?: int,
     *     device_identifier?: string
     * }  $filters
     */
    public function filteredAndroidQuery(array $filters): Builder
    {
        $from = $this->parseDate($filters['date_from'] ?? null) ?? Carbon::now()->subDays(13)->toDateString();
        $to = $this->parseDate($filters['date_to'] ?? null) ?? Carbon::now()->toDateString();

        $query = AttendanceRequest::query()
            ->where('device_type', 'android')
            ->whereDate('request_date', '>=', $from)
            ->whereDate('request_date', '<=', $to);

        $sectorId = (int) ($filters['sector_id'] ?? 0);
        if ($sectorId > 0) {
            $query->where('sector_id', $sectorId);
        }

        $employeeId = (int) ($filters['employee_id'] ?? 0);
        if ($employeeId > 0) {
            $query->where('employee_id', $employeeId);
        }

        $device = trim((string) ($filters['device_identifier'] ?? ''));
        if ($device !== '') {
            $query->where('device_identifier', $device);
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
