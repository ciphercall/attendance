<?php

namespace App\Services\Reports;

use App\Models\Marketing\MktMarket;
use App\Models\Marketing\MktParty;
use App\Services\Erp\ErpLocalMasterDataReader;
use App\Services\Geo\AddressNormalizer;
use App\Support\Marketing\FarmType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

class MarketingPartiesReportQuery
{
    public function __construct(private ErpLocalMasterDataReader $localMaster) {}

    /**
     * @param  array{
     *     q?: string,
     *     status?: string,
     *     market_id?: int,
     *     employee_id?: int,
     *     farm_type?: string,
     *     visit_type?: string
     * }  $filters
     * @param  list<string>  $partyTypes
     * @return array{
     *     kpis: array<string, int>,
     *     rows: Collection<int, array<string, mixed>>,
     *     markets: Collection<int, array{id: int, name: string}>,
     *     farm_types: Collection<int, string>,
     *     visit_types: list<array{value: string, label: string}>
     * }
     */
    public function build(array $filters, array $partyTypes): array
    {
        $query = $this->filteredQuery($filters, $partyTypes);
        $rows = (clone $query)
            ->with(['market:id,name', 'attachments'])
            ->withCount(['farmSurveys', 'visits'])
            ->orderBy('name')
            ->limit(500)
            ->get();

        $pins = $rows->flatMap(fn (MktParty $party) => [
            (int) ($party->owner_employee_id ?? 0),
            (int) ($party->created_by_employee_id ?? 0),
        ])->filter()->unique()->values()->all();
        $profiles = $this->localMaster->profilesByPins($pins);
        $normalizer = app(AddressNormalizer::class);

        $enriched = $rows->map(function (MktParty $party) use ($profiles, $normalizer) {
            $point = MarketingReportSupport::usableCoord($party->lat, $party->lng);
            $ownerPin = (int) ($party->owner_employee_id ?? 0);
            $createdPin = (int) ($party->created_by_employee_id ?? 0);
            $ownerName = $ownerPin > 0
                ? ($profiles[$ownerPin]['name'] ?? "Employee #{$ownerPin}")
                : '—';

            return [
                'id' => (int) $party->id,
                'name' => (string) ($party->name ?? '—'),
                'trade_name' => (string) ($party->trade_name ?? '—'),
                'party_type' => (string) ($party->party_type ?? '—'),
                'phone' => (string) ($party->phone ?? '—'),
                'contact_person' => (string) ($party->contact_person ?: $party->owner_name ?: '—'),
                'market_name' => (string) ($party->market?->name ?? '—'),
                // Names are stored on the row rather than resolved through a
                // master. A row written before the name columns existed shows '—'.
                'zone_name' => (string) ($party->zone_name ?: '—'),
                'company_name' => (string) ($party->company_name ?: '—'),
                'sector_name' => (string) ($party->sector_name ?: '—'),
                // HRM's portable sector code, stored beside the name. Null on a
                // row written before the column existed and not backfilled yet,
                // which the grids render as a plain name.
                'sector_code' => $party->sector_code !== null ? (int) $party->sector_code : null,
                // "Farm type" in the UI; the column predates the label.
                'visit_type' => FarmType::label($party->visit_type),
                'visit_type_raw' => (string) ($party->visit_type ?? ''),
                // "Farm category" in the UI (broiler / layer / color).
                'farm_type' => (string) ($party->farm_type ?? '—'),
                'capacity' => $party->capacity !== null ? (string) $party->capacity : '—',
                'status' => (string) ($party->status ?? '—'),
                'lead_status' => (string) ($party->lead_status ?? '—'),
                'gelender' => (string) ($party->gelender ?? '—'),
                'customer_type' => (string) ($party->customer_type ?? '—'),
                'business_type' => (string) ($party->business_type ?? '—'),
                'owner_employee_id' => $ownerPin,
                'owner_name' => $ownerName,
                'created_by_employee_id' => $createdPin,
                'address' => (string) ($party->address ?? '—'),
                // Cleaned, display-only copy: the raw column stays untouched so
                // the stored value can still be audited.
                'address_display' => $normalizer->clean($party->address),
                'lat' => $point['lat'] ?? null,
                'lng' => $point['lng'] ?? null,
                'coords' => MarketingReportSupport::formatCoord(
                    $point['lat'] ?? null,
                    $point['lng'] ?? null,
                ),
                'photos' => MarketingReportSupport::photos($party->attachments),
                'detail' => $this->detail($party, $ownerName, $normalizer),
            ];
        });

        return [
            'kpis' => [
                'total' => $enriched->count(),
                'active' => $enriched->where('status', 'active')->count(),
                'with_coords' => $enriched->filter(fn (array $row) => $row['lat'] !== null)->count(),
            ],
            'rows' => $enriched,
            'total_matched' => $enriched->count(),
            'markets' => $this->markets(),
            'zones' => $this->zones(),
            'farm_types' => MktParty::query()
                ->whereIn('party_type', $partyTypes)
                ->whereNotNull('farm_type')
                ->where('farm_type', '!=', '')
                ->distinct()
                ->orderBy('farm_type')
                ->pluck('farm_type')
                ->map(fn ($value) => (string) $value)
                ->values(),
            'visit_types' => FarmType::options(),
        ];
    }

    /**
     * Everything the expandable grid row shows, so opening a row rarely means
     * opening the detail page. Built from already-loaded relations and counts.
     *
     * @return array<string, mixed>
     */
    private function detail(MktParty $party, string $ownerName, AddressNormalizer $normalizer): array
    {
        $photos = MarketingReportSupport::photos($party->attachments);

        $fields = [
            'Farm type' => FarmType::label($party->visit_type),
            'Farm category' => (string) ($party->farm_type ?: '—'),
            'Capacity' => trim(implode(' ', array_filter([
                $party->capacity !== null ? (string) $party->capacity : null,
                $party->capacity_unit_id !== null ? 'unit #'.$party->capacity_unit_id : null,
            ]))) ?: '—',
            'Market' => (string) ($party->market?->name ?: '—'),
            'Zone' => (string) ($party->zone_name ?: '—'),
            'Company / sector' => trim(implode(' · ', array_filter([
                (string) ($party->company_name ?: ''),
                (string) ($party->sector_name ?: ''),
            ]))) ?: '—',
            'Owner' => $ownerName,
            'Phone' => (string) ($party->phone ?: '—'),
            'Alt phone' => (string) ($party->alt_phone ?: '—'),
            'Email' => (string) ($party->email ?: '—'),
            'Address' => $normalizer->clean($party->address) ?: '—',
            'Farm code' => (string) ($party->code ?: '—'),
            'Business years' => $party->business_years !== null ? (string) $party->business_years : '—',
            'NID' => (string) ($party->nid_no ?: '—'),
            'Trade licence' => (string) ($party->trade_license_no ?: '—'),
            'Status' => (string) ($party->status ?: '—'),
            'Coordinates' => MarketingReportSupport::formatCoord($party->lat, $party->lng) ?: '—',
        ];

        return [
            'fields' => $fields,
            'stats' => [
                'surveys' => (int) ($party->farm_surveys_count ?? 0),
                'visits' => (int) ($party->visits_count ?? 0),
            ],
            'photos' => array_slice($photos, 0, 8),
            'photo_count' => count($photos),
            'href' => Route::has('reports.farms.show')
                ? route('reports.farms.show', $party->id)
                : null,
            'maps' => ($party->lat && $party->lng)
                ? 'https://www.google.com/maps?q='.$party->lat.','.$party->lng
                : null,
        ];
    }

    /**
     * @param  array{
     *     q?: string,
     *     status?: string,
     *     market_id?: int,
     *     employee_id?: int,
     *     farm_type?: string,
     *     visit_type?: string
     * }  $filters
     * @param  list<string>  $partyTypes
     */
    private function filteredQuery(array $filters, array $partyTypes): Builder
    {
        $query = MktParty::query()->whereIn('party_type', $partyTypes);

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%'.$q.'%';
            $query->where(function (Builder $inner) use ($like) {
                $inner->where('name', 'like', $like)
                    ->orWhere('trade_name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('alt_phone', 'like', $like)
                    ->orWhere('contact_person', 'like', $like)
                    ->orWhere('owner_name', 'like', $like)
                    ->orWhere('code', 'like', $like)
                    ->orWhere('address', 'like', $like);
            });
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $marketId = (int) ($filters['market_id'] ?? 0);
        if ($marketId > 0) {
            $query->where('market_id', $marketId);
        }

        $zoneId = (int) ($filters['zone_id'] ?? 0);
        if ($zoneId > 0) {
            $query->where('zone_id', $zoneId);
        }

        $employeeId = (int) ($filters['employee_id'] ?? 0);
        if ($employeeId > 0) {
            $query->where(function (Builder $inner) use ($employeeId) {
                $inner->where('owner_employee_id', $employeeId)
                    ->orWhere('created_by_employee_id', $employeeId);
            });
        }

        $farmType = trim((string) ($filters['farm_type'] ?? ''));
        if ($farmType !== '' && $farmType !== 'all') {
            $query->where('farm_type', $farmType);
        }

        $visitType = trim((string) ($filters['visit_type'] ?? ''));
        if ($visitType !== '' && $visitType !== 'all') {
            if ($visitType === 'none') {
                $query->where(function (Builder $inner) {
                    $inner->whereNull('visit_type')->orWhere('visit_type', '');
                });
            } elseif (FarmType::isValid($visitType)) {
                $query->where('visit_type', $visitType);
            }
        }

        return $query;
    }

    /**
     * @return Collection<int, array{id: int, name: string}>
     */
    private function markets(): Collection
    {
        return MktMarket::query()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (MktMarket $market) => [
                'id' => (int) $market->id,
                'name' => (string) $market->name,
            ]);
    }

    /**
     * Zones present in the party's own data, for the zone filter.
     *
     * Harvested from the rows rather than a master table, so the dropdown is
     * populated on a database that has never held an org master.
     *
     * @return Collection<int, array{id: int, name: string}>
     */
    private function zones(): Collection
    {
        return MktParty::query()
            ->whereNotNull('zone_id')
            ->distinct()
            ->orderBy('zone_name')
            ->get(['zone_id', 'zone_name'])
            ->map(fn (MktParty $party) => [
                'id' => (int) $party->zone_id,
                'name' => (string) ($party->zone_name ?: 'Zone #'.$party->zone_id),
            ])
            ->unique('id')
            ->values();
    }
}
