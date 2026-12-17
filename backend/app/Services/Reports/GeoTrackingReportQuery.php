<?php

namespace App\Services\Reports;

use App\Models\MobileLocationPing;
use App\Services\Erp\ErpLocalMasterDataReader;
use App\Services\Geo\AddressNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class GeoTrackingReportQuery
{
    public function __construct(
        private ErpLocalMasterDataReader $localMaster,
        private GeoMasterDataFilterService $masterDataFilter,
    ) {}

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     employee_id?: int,
     *     max_accuracy_m?: float|int|null,
     *     sector_id?: int,
     *     department_id?: int,
     *     designation_id?: int,
     *     device_id?: string
     * }  $filters
     * @return array{
     *     kpis: array<string, int|float>,
     *     pings: Collection<int, array<string, mixed>>,
     *     employees: Collection<int, array<string, mixed>>,
     *     map_points: array<int, array{lat: float, lng: float, label: string, captured_at: string, accuracy_m: float|null}>
     * }
     */
    public function build(array $filters): array
    {
        $base = $this->filteredQuery($filters);
        $pings = (clone $base)
            ->orderByDesc('captured_at')
            ->limit(1000)
            ->get();

        $pins = $pings->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $profiles = $this->localMaster->profilesByPins($pins);
        $normalizer = app(AddressNormalizer::class);

        $enriched = $pings->map(function (MobileLocationPing $ping) use ($profiles, $normalizer) {
            $pin = (int) $ping->employee_id;

            return [
                'id' => (int) $ping->id,
                'employee_id' => $pin,
                'employee_name' => $profiles[$pin]['name'] ?? "Employee #{$pin}",
                'lat' => (float) $ping->lat,
                'lng' => (float) $ping->lng,
                'coords' => $normalizer->formatCoords($ping->lat, $ping->lng),
                'address' => (string) ($ping->address ?? ''),
                // Cleaned, display-only copy: the raw column stays untouched so
                // the device payload can still be audited.
                'address_display' => $normalizer->clean($ping->address),
                'accuracy_m' => $ping->accuracy_m !== null ? (float) $ping->accuracy_m : null,
                'captured_at' => optional($ping->captured_at)?->toDateTimeString() ?? '',
                'source' => (string) ($ping->source ?? '—'),
                'device_id' => (string) ($ping->device_id ?? '—'),
            ];
        });

        $byEmployee = $enriched->groupBy('employee_id')->map(function (Collection $group, $employeeId) {
            $lats = $group->pluck('lat')->filter()->values();
            $lngs = $group->pluck('lng')->filter()->values();
            $span = 0.0;
            if ($lats->count() > 0 && $lngs->count() > 0) {
                $span = abs(($lats->max() - $lats->min()) + ($lngs->max() - $lngs->min()));
            }

            return [
                'employee_id' => (int) $employeeId,
                'employee_name' => (string) $group->first()['employee_name'],
                'ping_count' => $group->count(),
                'last_ping' => (string) $group->first()['captured_at'],
                'span_deg' => round($span, 5),
            ];
        })->sortByDesc('ping_count')->values();

        $mapPoints = $enriched
            ->filter(fn (array $row) => $row['lat'] != 0.0 || $row['lng'] != 0.0)
            ->take(500)
            ->values()
            ->map(fn (array $row) => [
                'lat' => $row['lat'],
                'lng' => $row['lng'],
                'label' => $row['employee_name'],
                'captured_at' => $row['captured_at'],
                'accuracy_m' => $row['accuracy_m'],
            ])
            ->all();

        return [
            'kpis' => [
                'total_pings' => $enriched->count(),
                'unique_employees' => $byEmployee->count(),
                'avg_accuracy_m' => round((float) $enriched->avg(fn (array $row) => $row['accuracy_m'] ?? 0), 1),
            ],
            'pings' => $enriched,
            'employees' => $byEmployee,
            'map_points' => $mapPoints,
        ];
    }

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     employee_id?: int,
     *     max_accuracy_m?: float|int|null,
     *     sector_id?: int,
     *     department_id?: int,
     *     designation_id?: int,
     *     device_id?: string
     * }  $filters
     */
    public function filteredQuery(array $filters): Builder
    {
        $from = $this->parseDate($filters['date_from'] ?? null) ?? Carbon::now()->subDays(13)->toDateString();
        $to = $this->parseDate($filters['date_to'] ?? null) ?? Carbon::now()->toDateString();

        $query = MobileLocationPing::query()
            ->whereDate('captured_at', '>=', $from)
            ->whereDate('captured_at', '<=', $to);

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

        $maxAccuracy = $filters['max_accuracy_m'] ?? null;
        if ($maxAccuracy !== null && $maxAccuracy !== '' && is_numeric($maxAccuracy) && (float) $maxAccuracy > 0) {
            $query->where(function (Builder $builder) use ($maxAccuracy) {
                $builder->whereNull('accuracy_m')
                    ->orWhere('accuracy_m', '<=', (float) $maxAccuracy);
            });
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
