<?php

namespace App\Services\Reports;

use App\Models\Marketing\MktMarket;
use App\Models\Marketing\MktParty;
use App\Models\Marketing\MktVisit;
use App\Services\Erp\ErpLocalMasterDataReader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MarketingVisitsReportQuery
{
    public const SCOPE_MARKET = 'market';

    public const SCOPE_DEALER = 'dealer';

    public function __construct(private ErpLocalMasterDataReader $localMaster) {}

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     market_id?: int,
     *     employee_id?: int,
     *     status?: string,
     *     visit_type?: string,
     *     zone_id?: int,
     *     geo?: string,
     *     q?: string,
     *     max_rows?: int
     * }  $filters
     * @return array{
     *     kpis: array<string, int>,
     *     rows: Collection<int, array<string, mixed>>,
     *     map_points: array<int, array{lat: float, lng: float, label: string, captured_at: string, accuracy_m: float|null}>,
     *     markets: Collection<int, array{id: int, name: string}>,
     *     zones: Collection<int, array{id: int, name: string}>
     * }
     */
    public function build(array $filters, string $scope): array
    {
        [$from, $to] = MarketingReportSupport::dateRange($filters);
        $query = $this->filteredQuery($filters, $scope, $from, $to);
        $maxRows = $this->maxRows($filters);

        $visits = (clone $query)
            ->with(['party:id,name,party_type,lat,lng,market_id', 'market:id,name', 'attachments'])
            ->orderByDesc('visit_date')
            ->orderByDesc('id')
            ->limit($maxRows)
            ->get();

        $pins = $visits->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->filter()->values()->all();
        $profiles = $this->localMaster->profilesByPins($pins);

        $mapPoints = [];
        $enriched = $visits->map(function (MktVisit $visit) use ($profiles, &$mapPoints) {
            $pin = (int) $visit->employee_id;
            $employeeName = $profiles[$pin]['name'] ?? "Employee #{$pin}";
            $partyName = (string) ($visit->party?->name ?? '—');
            $marketName = (string) ($visit->market?->name ?? '—');
            $point = MarketingReportSupport::usableCoord($visit->check_in_lat, $visit->check_in_lng)
                ?? MarketingReportSupport::usableCoord($visit->check_out_lat, $visit->check_out_lng)
                ?? MarketingReportSupport::usableCoord($visit->party?->lat, $visit->party?->lng);
            $capturedAt = optional($visit->check_in_at)?->toDateTimeString()
                ?: optional($visit->visit_date)?->toDateString()
                ?: '';
            $label = trim($partyName.' · '.$employeeName, ' ·');
            $mapPoint = MarketingReportSupport::mapPoint($point, $label, $capturedAt);
            if ($mapPoint !== null) {
                $mapPoints[] = $mapPoint;
            }

            return [
                'id' => (int) $visit->id,
                'visit_no' => (string) ($visit->visit_no ?? '—'),
                'visit_date' => optional($visit->visit_date)->toDateString() ?? '—',
                'employee_id' => $pin,
                'employee_name' => $employeeName,
                'party_name' => $partyName,
                'party_type' => (string) ($visit->party?->party_type ?? '—'),
                'market_name' => $marketName,
                'visit_type' => (string) ($visit->visit_type ?? '—'),
                'check_in_at' => optional($visit->check_in_at)?->format('Y-m-d H:i') ?? '—',
                'check_out_at' => optional($visit->check_out_at)?->format('Y-m-d H:i') ?? '—',
                'outcome' => (string) ($visit->outcome ?: $visit->result ?: '—'),
                'status' => (string) ($visit->status ?? '—'),
                'coords' => $point !== null
                    ? MarketingReportSupport::formatCoord($point['lat'], $point['lng'])
                    : '—',
                'has_geo' => $point !== null,
                'photos' => MarketingReportSupport::photos($visit->attachments),
            ];
        });

        return [
            'kpis' => [
                'total' => $enriched->count(),
                'with_geo' => $enriched->where('has_geo', true)->count(),
                'employees' => $enriched->pluck('employee_id')->unique()->filter()->count(),
            ],
            'rows' => $enriched,
            'map_points' => array_slice($mapPoints, 0, 500),
            'markets' => MktMarket::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (MktMarket $market) => [
                    'id' => (int) $market->id,
                    'name' => (string) $market->name,
                ]),
            'zones' => $this->zoneOptions(),
            'total_matched' => (clone $query)->count(),
        ];
    }

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     market_id?: int,
     *     employee_id?: int,
     *     status?: string,
     *     visit_type?: string,
     *     zone_id?: int,
     *     geo?: string,
     *     q?: string
     * }  $filters
     */
    private function filteredQuery(array $filters, string $scope, string $from, string $to): Builder
    {
        $query = MktVisit::query()
            ->whereDate('visit_date', '>=', $from)
            ->whereDate('visit_date', '<=', $to);

        $marketId = (int) ($filters['market_id'] ?? 0);

        if ($scope === self::SCOPE_DEALER) {
            $query->whereHas('party', fn (Builder $party) => $party->where('party_type', 'dealer'));
            if ($marketId > 0) {
                $query->where(function (Builder $inner) use ($marketId) {
                    $inner->where('market_id', $marketId)
                        ->orWhereHas('party', fn (Builder $party) => $party->where('market_id', $marketId));
                });
            }
        } else {
            if ($marketId > 0) {
                $query->where(function (Builder $inner) use ($marketId) {
                    $inner->where('market_id', $marketId)
                        ->orWhereHas('party', fn (Builder $party) => $party->where('market_id', $marketId));
                });
            } else {
                $query->where(function (Builder $inner) {
                    $inner->whereNotNull('market_id')
                        ->orWhereHas('party', fn (Builder $party) => $party->whereNotNull('market_id'));
                });
            }
        }

        $employeeId = (int) ($filters['employee_id'] ?? 0);
        if ($employeeId > 0) {
            $query->where('employee_id', $employeeId);
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $visitType = trim((string) ($filters['visit_type'] ?? ''));
        if ($visitType !== '' && $visitType !== 'all') {
            $query->where('visit_type', $visitType);
        }

        $zoneId = (int) ($filters['zone_id'] ?? 0);
        if ($zoneId > 0) {
            $query->where(function (Builder $inner) use ($zoneId) {
                $inner->where('zone_id', $zoneId)
                    ->orWhereHas('party', fn (Builder $party) => $party->where('zone_id', $zoneId));
            });
        }

        $geo = trim((string) ($filters['geo'] ?? ''));
        if ($geo === 'with') {
            $query->where(function (Builder $inner) {
                $inner->where(fn (Builder $q) => $q->whereNotNull('check_in_lat')->where('check_in_lat', '!=', 0))
                    ->orWhere(fn (Builder $q) => $q->whereNotNull('check_out_lat')->where('check_out_lat', '!=', 0))
                    ->orWhereHas('party', fn (Builder $party) => $party->whereNotNull('lat')->where('lat', '!=', 0));
            });
        } elseif ($geo === 'without') {
            $query->where(function (Builder $inner) {
                $inner->where(fn (Builder $q) => $q->whereNull('check_in_lat')->orWhere('check_in_lat', 0))
                    ->where(fn (Builder $q) => $q->whereNull('check_out_lat')->orWhere('check_out_lat', 0))
                    ->whereDoesntHave('party', fn (Builder $party) => $party->whereNotNull('lat')->where('lat', '!=', 0));
            });
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%'.$q.'%';
            $query->where(function (Builder $inner) use ($like) {
                $inner->where('visit_no', 'like', $like)
                    ->orWhere('purpose', 'like', $like)
                    ->orWhere('outcome', 'like', $like)
                    ->orWhere('result', 'like', $like)
                    ->orWhereHas('party', fn (Builder $party) => $party->where('name', 'like', $like))
                    ->orWhereHas('market', fn (Builder $market) => $market->where('name', 'like', $like));
            });
        }

        return $query;
    }

    private function maxRows(array $filters): int
    {
        $maxRows = (int) ($filters['max_rows'] ?? 0);

        return $maxRows > 0 ? min($maxRows, 5000) : 500;
    }

    /**
     * Distinct zone id/name pairs seen on visits or their parties.
     *
     * @return Collection<int, array{id: int, name: string}>
     */
    private function zoneOptions(): Collection
    {
        $visitZones = MktVisit::query()
            ->whereNotNull('zone_id')
            ->distinct()
            ->get(['zone_id', 'zone_name']);

        $partyZones = MktParty::query()
            ->whereNotNull('zone_id')
            ->distinct()
            ->get(['zone_id', 'zone_name']);

        return $visitZones
            ->concat($partyZones)
            ->map(fn ($row) => [
                'id' => (int) $row->zone_id,
                'name' => (string) ($row->zone_name ?? 'Zone #'.$row->zone_id),
            ])
            ->unique('id')
            ->sortBy('name')
            ->values();
    }
}
