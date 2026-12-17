<?php

namespace App\Services\Reports;

use App\Models\Marketing\MktMarket;
use App\Services\Erp\ErpLocalMasterDataReader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MarketingMarketsReportQuery
{
    public function __construct(private ErpLocalMasterDataReader $localMaster) {}

    /**
     * @param  array{
     *     q?: string,
     *     status?: string,
     *     division?: string,
     *     district?: string,
     *     upazila?: string,
     *     zone_id?: int,
     *     employee_id?: int
     * }  $filters
     * @return array{
     *     kpis: array<string, int>,
     *     rows: Collection<int, array<string, mixed>>,
     *     divisions: Collection<int, string>,
     *     districts: Collection<int, string>,
     *     upazilas: Collection<int, string>,
     *     zones: Collection<int, array{id: int, name: string}>
     * }
     */
    public function build(array $filters): array
    {
        $query = $this->filteredQuery($filters);
        $rows = (clone $query)
            ->with('attachments')
            ->orderBy('name')
            ->limit(500)
            ->get();

        // Resolve the officer who filed (or last touched) each market, exactly
        // the way the dealer and farm reports resolve their owner.
        $pins = $rows->flatMap(fn (MktMarket $market) => [
            (int) ($market->created_by_employee_id ?? 0),
            (int) ($market->updated_by_employee_id ?? 0),
        ])->filter()->unique()->values()->all();
        $profiles = $this->localMaster->profilesByPins($pins);

        $enriched = $rows->map(function (MktMarket $market) use ($profiles) {
            $point = MarketingReportSupport::usableCoord($market->lat, $market->lng);

            // The creator is the owner; a market written before that column
            // existed falls back to whoever last updated it.
            $ownerPin = (int) ($market->created_by_employee_id ?? 0);
            if ($ownerPin <= 0) {
                $ownerPin = (int) ($market->updated_by_employee_id ?? 0);
            }
            $ownerName = $ownerPin > 0
                ? ($profiles[$ownerPin]['name'] ?? "Employee #{$ownerPin}")
                : '—';

            return [
                'id' => (int) $market->id,
                'name' => (string) ($market->name ?? '—'),
                'code' => (string) ($market->code ?? '—'),
                'division' => (string) ($market->division_name ?? '—'),
                'district' => (string) ($market->district ?? '—'),
                'upazila' => (string) ($market->upazila ?? '—'),
                'union' => (string) ($market->union_name ?? '—'),
                'village' => (string) ($market->village_name ?? '—'),
                'address' => (string) ($market->address ?? '—'),
                'phone' => (string) ($market->phone ?? '—'),
                // Names are stored on the row rather than resolved through a
                // master. A row written before the name columns existed shows '—'.
                'zone_name' => (string) ($market->zone_name ?: '—'),
                'company_name' => (string) ($market->company_name ?: '—'),
                'sector_name' => (string) ($market->sector_name ?: '—'),
                // HRM's portable sector code, stored beside the name. Null on a
                // row written before the column existed and not backfilled yet,
                // which the grid renders as a plain name.
                'sector_code' => $market->sector_code !== null ? (int) $market->sector_code : null,
                'status' => (string) ($market->status ?? '—'),
                'owner_employee_id' => $ownerPin,
                'owner_name' => $ownerName,
                'created_by_employee_id' => (int) ($market->created_by_employee_id ?? 0),
                'lat' => $point['lat'] ?? null,
                'lng' => $point['lng'] ?? null,
                'coords' => MarketingReportSupport::formatCoord(
                    $point['lat'] ?? null,
                    $point['lng'] ?? null,
                ),
                'photos' => MarketingReportSupport::photos($market->attachments),
            ];
        });

        $withCoords = $enriched->filter(fn (array $row) => $row['lat'] !== null)->count();

        return [
            'kpis' => [
                'total' => $enriched->count(),
                'active' => $enriched->where('status', 'active')->count(),
                'with_coords' => $withCoords,
            ],
            'rows' => $enriched,
    'total_matched' => $enriched->count(),
            'divisions' => $this->distinctValues('division_name'),
            'districts' => $this->distinctValues('district'),
            'upazilas' => $this->distinctValues('upazila'),
            'zones' => $this->zones(),
        ];
    }

    /**
     * @param  array{
     *     q?: string,
     *     status?: string,
     *     division?: string,
     *     district?: string,
     *     upazila?: string,
     *     zone_id?: int,
     *     employee_id?: int
     * }  $filters
     */
    private function filteredQuery(array $filters): Builder
    {
        $query = MktMarket::query();

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%'.$q.'%';
            $query->where(function (Builder $inner) use ($like) {
                $inner->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like)
                    ->orWhere('district', 'like', $like)
                    ->orWhere('upazila', 'like', $like)
                    ->orWhere('division_name', 'like', $like)
                    ->orWhere('union_name', 'like', $like)
                    ->orWhere('village_name', 'like', $like)
                    ->orWhere('address', 'like', $like);
            });
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $division = trim((string) ($filters['division'] ?? ''));
        if ($division !== '' && $division !== 'all') {
            $query->where('division_name', $division);
        }

        $district = trim((string) ($filters['district'] ?? ''));
        if ($district !== '' && $district !== 'all') {
            $query->where('district', $district);
        }

        $upazila = trim((string) ($filters['upazila'] ?? ''));
        if ($upazila !== '' && $upazila !== 'all') {
            $query->where('upazila', $upazila);
        }

        // Zone and employee filters bring markets to parity with the dealer and
        // farm pages, which have carried both since the org master landed.
        $zoneId = (int) ($filters['zone_id'] ?? 0);
        if ($zoneId > 0) {
            $query->where('zone_id', $zoneId);
        }

        $employeeId = (int) ($filters['employee_id'] ?? 0);
        if ($employeeId > 0) {
            $query->where(function (Builder $inner) use ($employeeId) {
                $inner->where('created_by_employee_id', $employeeId)
                    ->orWhere('updated_by_employee_id', $employeeId);
            });
        }

        return $query;
    }

    /**
     * Zones present in the market data, for the zone filter.
     *
     * Harvested from the rows rather than a master table, so the dropdown fills
     * on a database that has never held an org master.
     *
     * @return Collection<int, array{id: int, name: string}>
     */
    private function zones(): Collection
    {
        return MktMarket::query()
            ->whereNotNull('zone_id')
            ->distinct()
            ->orderBy('zone_name')
            ->get(['zone_id', 'zone_name'])
            ->map(fn (MktMarket $market) => [
                'id' => (int) $market->zone_id,
                'name' => (string) ($market->zone_name ?: 'Zone #'.$market->zone_id),
            ])
            ->unique('id')
            ->values();
    }

    /**
     * @return Collection<int, string>
     */
    private function distinctValues(string $column): Collection
    {
        return MktMarket::query()
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->distinct()
            ->orderBy($column)
            ->pluck($column)
            ->map(fn ($value) => (string) $value)
            ->values();
    }
}
