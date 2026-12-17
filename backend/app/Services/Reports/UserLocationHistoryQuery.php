<?php

namespace App\Services\Reports;

use App\Models\MobileLocationPing;
use App\Services\Erp\ErpLocalMasterDataReader;
use App\Services\Geo\AddressNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class UserLocationHistoryQuery
{
    public function __construct(
        private ErpLocalMasterDataReader $localMaster,
        private GeoMasterDataFilterService $masterDataFilter,
    ) {}

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     time_from?: string,
     *     time_to?: string,
     *     employee_id?: int,
     *     source?: string,
     *     max_accuracy_m?: int,
     *     q?: string,
     *     max_rows?: int,
     *     sector_id?: int,
     *     department_id?: int,
     *     designation_id?: int,
     *     device_id?: string
     * }  $filters
     * @return array{
     *     kpis: array<string, mixed>,
     *     pings: Collection<int, array<string, mixed>>,
     *     trail: array<int, array<string, mixed>>,
     *     sources: Collection<int, string>
     * }
     */
    public function build(array $filters): array
    {
        [$from, $to] = MarketingReportSupport::dateRange($filters);
        $query = $this->filteredQuery($filters, $from, $to);
        $maxRows = $this->maxRows($filters);
        $normalizer = app(AddressNormalizer::class);

        $pings = (clone $query)
            ->orderByDesc('captured_at')
            ->limit($maxRows)
            ->get();

        $pins = $pings->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->filter()->values()->all();
        $profiles = $this->localMaster->profilesByPins($pins);

        // Pings carry only the employee pin; the sector (and HRM's portable
        // sector code) comes from the employee's mirrored profile.
        $sectorIds = collect($profiles)
            ->pluck('sector_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        $sectors = $this->localMaster->sectorsByIds($sectorIds);

        $rows = $pings->map(function (MobileLocationPing $ping) use ($profiles, $sectors, $normalizer) {
            $pin = (int) $ping->employee_id;
            $employeeName = $profiles[$pin]['name'] ?? "Employee #{$pin}";
            $sectorId = isset($profiles[$pin]['sector_id']) ? (int) $profiles[$pin]['sector_id'] : 0;
            $sector = $sectorId > 0 ? ($sectors[$sectorId] ?? null) : null;

            return [
                'id' => (int) $ping->id,
                'employee_id' => $pin,
                'employee_name' => $employeeName,
                'sector_id' => $sectorId > 0 ? $sectorId : null,
                'sector_name' => $sector['name'] ?? '—',
                'sector_code' => $sector['sector_code'] ?? null,
                'captured_at' => optional($ping->captured_at)->format('Y-m-d H:i:s') ?? '—',
                'lat' => $ping->lat,
                'lng' => $ping->lng,
                'coords' => MarketingReportSupport::formatCoord($ping->lat, $ping->lng),
                'address' => (string) ($ping->address ?? '—'),
                // Cleaned, display-only copy: the raw column stays untouched so
                // the device payload can still be audited.
                'address_display' => $normalizer->clean($ping->address),
                'accuracy_m' => $ping->accuracy_m,
                'source' => (string) ($ping->source ?? 'foreground'),
                'device_id' => (string) ($ping->device_id ?? '—'),
            ];
        });

        $seqPerEmployee = [];
        $trail = $pings
            ->sortBy(fn (MobileLocationPing $ping) => $ping->captured_at?->getTimestamp() ?? 0)
            ->values()
            ->map(function (MobileLocationPing $ping) use ($profiles, &$seqPerEmployee, $normalizer) {
                $point = MarketingReportSupport::usableCoord($ping->lat, $ping->lng);
                if ($point === null) {
                    return null;
                }
                $pin = (int) $ping->employee_id;
                $seqPerEmployee[$pin] = ($seqPerEmployee[$pin] ?? 0) + 1;

                return [
                    'lat' => $point['lat'],
                    'lng' => $point['lng'],
                    'coords' => $normalizer->formatCoords($point['lat'], $point['lng']),
                    'seq' => $seqPerEmployee[$pin],
                    'group' => $pin,
                    'label' => $profiles[$pin]['name'] ?? "Employee #{$pin}",
                    'captured_at' => optional($ping->captured_at)->format('Y-m-d H:i:s') ?? '',
                    'accuracy_m' => $ping->accuracy_m !== null ? (float) $ping->accuracy_m : null,
                    'address' => (string) ($ping->address ?? ''),
                    'address_display' => $normalizer->clean($ping->address),
                ];
            })
            ->filter()
            ->values()
            ->all();

        $employeeIds = $pings->pluck('employee_id')->unique();
        $avgAccuracy = $pings->pluck('accuracy_m')->filter(fn ($v) => $v !== null);

        return [
            'kpis' => [
                'total' => $pings->count(),
                'total_matched' => (clone $query)->count(),
                'employees' => $employeeIds->count(),
                'avg_accuracy_m' => $avgAccuracy->isNotEmpty() ? round($avgAccuracy->avg(), 1) : null,
                'first_seen' => optional($pings->min('captured_at'))->format('Y-m-d H:i'),
                'last_seen' => optional($pings->max('captured_at'))->format('Y-m-d H:i'),
            ],
            'pings' => $rows,
            'trail' => $trail,
            'sources' => MobileLocationPing::query()
                ->whereNotNull('source')
                ->where('source', '!=', '')
                ->distinct()
                ->orderBy('source')
                ->pluck('source')
                ->map(fn ($value) => (string) $value)
                ->values(),
        ];
    }

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     time_from?: string,
     *     time_to?: string,
     *     employee_id?: int,
     *     source?: string,
     *     max_accuracy_m?: int,
     *     q?: string,
     *     sector_id?: int,
     *     department_id?: int,
     *     designation_id?: int,
     *     device_id?: string
     * }  $filters
     */
    private function filteredQuery(array $filters, string $from, string $to): Builder
    {
        $query = MobileLocationPing::query()
            ->whereBetween('captured_at', ["{$from} 00:00:00", "{$to} 23:59:59"]);

        $employeeId = (int) ($filters['employee_id'] ?? 0);
        if ($employeeId > 0) {
            $query->where('employee_id', $employeeId);
        }

        $masterData = [
            'sector_id' => (int) ($filters['sector_id'] ?? 0),
            'department_id' => (int) ($filters['department_id'] ?? 0),
            'designation_id' => (int) ($filters['designation_id'] ?? 0),
        ];
        if ($this->masterDataFilter->isActive($masterData)) {
            // mobile_location_pings stores the ERP pin (or erp_employee_id)
            // in employee_id, so master-data filters resolve the matching
            // employees' identifiers first. An empty match yields zero rows.
            $query->whereIn('employee_id', $this->masterDataFilter->matchingEmployeeIds($masterData));
        }

        $deviceId = trim((string) ($filters['device_id'] ?? ''));
        if ($deviceId !== '') {
            $query->where('device_id', $deviceId);
        }

        $timeFrom = $this->timeFilter($filters['time_from'] ?? null);
        if ($timeFrom !== null) {
            $query->whereTime('captured_at', '>=', $timeFrom);
        }

        $timeTo = $this->timeFilter($filters['time_to'] ?? null);
        if ($timeTo !== null) {
            $query->whereTime('captured_at', '<=', $timeTo);
        }

        $source = trim((string) ($filters['source'] ?? ''));
        if ($source !== '' && $source !== 'all') {
            $query->where('source', $source);
        }

        $maxAccuracy = (int) ($filters['max_accuracy_m'] ?? 0);
        if ($maxAccuracy > 0) {
            $query->where(function (Builder $inner) use ($maxAccuracy) {
                $inner->whereNull('accuracy_m')
                    ->orWhere('accuracy_m', '<=', $maxAccuracy);
            });
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $query->where('address', 'like', '%'.$q.'%');
        }

        return $query;
    }

    private function timeFilter(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $value) === 1
            ? (strlen($value) === 5 ? $value.':00' : $value)
            : null;
    }

    private function maxRows(array $filters): int
    {
        $maxRows = (int) ($filters['max_rows'] ?? 0);

        return $maxRows > 0 ? min($maxRows, 5000) : 1000;
    }
}
