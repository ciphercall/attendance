<?php

namespace App\Services\Reports;

use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktMarket;
use App\Models\Marketing\MktParty;
use App\Services\Erp\ErpLocalMasterDataReader;
use App\Support\Marketing\FarmType;
use App\Support\Reports\FarmVisitReportFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

class MarketingFarmSurveysReportQuery
{
    public function __construct(private ErpLocalMasterDataReader $localMaster) {}

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     market_id?: int,
     *     employee_id?: int,
     *     survey_type?: string,
     *     status?: string,
     *     farm_type?: string,
     *     visit_type?: string,
     *     zone?: string,
     *     geo?: string,
     *     q?: string,
     *     max_rows?: int
     * }  $filters
     * @return array{
     *     kpis: array<string, int>,
     *     rows: Collection<int, array<string, mixed>>,
     *     map_points: array<int, array{lat: float, lng: float, label: string, captured_at: string, accuracy_m: float|null}>,
     *     markets: Collection<int, array{id: int, name: string}>,
     *     survey_types: Collection<int, string>,
     *     statuses: Collection<int, string>,
     *     farm_types: Collection<int, string>,
     *     visit_types: list<array{value: string, label: string}>,
     *     zones: Collection<int, string>
     * }
     */
    public function build(array $filters): array
    {
        [$from, $to] = MarketingReportSupport::dateRange($filters);
        $query = $this->filteredQuery($filters, $from, $to);

        $surveys = (clone $query)
            ->with([
                'party:id,name,party_type,lat,lng,market_id,farm_type,visit_type',
                'party.market:id,name',
                'dealerParty:id,name',
                'visit:id,check_in_at,check_in_lat,check_in_lng,check_out_lat,check_out_lng',
                'attachments',
            ])
            ->orderByDesc('survey_date')
            ->orderByDesc('id')
            ->limit($this->maxRows($filters))
            ->get();

        $pins = $surveys->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->filter()->values()->all();
        $profiles = $this->localMaster->profilesByPins($pins);

        $mapPoints = [];
        $enriched = $surveys->map(function (MktFarmSurvey $survey) use ($profiles, &$mapPoints) {
            $pin = (int) $survey->employee_id;
            $employeeName = $profiles[$pin]['name'] ?? "Employee #{$pin}";
            $partyName = (string) ($survey->party?->name ?? '—');
            $marketName = (string) ($survey->party?->market?->name ?? '—');
            $point = MarketingReportSupport::usableCoord($survey->visit?->check_in_lat, $survey->visit?->check_in_lng)
                ?? MarketingReportSupport::usableCoord($survey->visit?->check_out_lat, $survey->visit?->check_out_lng)
                ?? MarketingReportSupport::usableCoord($survey->party?->lat, $survey->party?->lng);
            $capturedAt = optional($survey->visit?->check_in_at)?->toDateTimeString()
                ?: optional($survey->survey_date)?->toDateString()
                ?: '';
            $label = trim($partyName.' · '.$employeeName, ' ·');
            $mapPoint = MarketingReportSupport::mapPoint($point, $label, $capturedAt);
            if ($mapPoint !== null) {
                $mapPoints[] = $mapPoint;
            }

            $summaryParts = array_filter([
                $survey->breed ? 'Breed '.$survey->breed : null,
                $survey->quantity !== null ? 'Qty '.$survey->quantity : null,
                $survey->production_percent !== null ? 'Prod '.$survey->production_percent.'%' : null,
                $survey->fcr !== null ? 'FCR '.$survey->fcr : null,
            ]);

            return [
                'id' => (int) $survey->id,
                'survey_date' => optional($survey->survey_date)->toDateString() ?? '—',
                'survey_type' => (string) ($survey->survey_type ?? '—'),
                'employee_id' => $pin,
                'employee_name' => $employeeName,
                'party_name' => $partyName,
                'dealer_name' => (string) ($survey->dealerParty?->name ?? '—'),
                'market_name' => $marketName,
                // "Farm type" comes from the farm itself, not the survey row.
                'visit_type' => FarmType::label($survey->party?->visit_type),
                'visit_type_raw' => (string) ($survey->party?->visit_type ?? ''),
                // "Farm category" is the survey-level broiler/layer/color value,
                // falling back to the farm's own category.
                'farm_type' => (string) ($survey->farm_type ?: ($survey->party?->farm_type ?? '—')),
                'summary' => $summaryParts !== [] ? implode(' · ', $summaryParts) : '—',
                'status' => (string) ($survey->status ?? '—'),
                'coords' => $point !== null
                    ? MarketingReportSupport::formatCoord($point['lat'], $point['lng'])
                    : '—',
                'has_geo' => $point !== null,
                'photos' => MarketingReportSupport::photos($survey->attachments),
                'detail' => $this->detail($survey, $employeeName, $point),
            ];
        });

        return [
            'kpis' => [
                'total' => $enriched->count(),
                'with_geo' => $enriched->where('has_geo', true)->count(),
                'farms' => $enriched->pluck('party_name')->unique()->filter(fn ($name) => $name !== '—')->count(),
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
            'survey_types' => MktFarmSurvey::query()
                ->whereNotNull('survey_type')
                ->where('survey_type', '!=', '')
                ->distinct()
                ->orderBy('survey_type')
                ->pluck('survey_type')
                ->map(fn ($value) => (string) $value)
                ->values(),
            'statuses' => MktFarmSurvey::query()
                ->whereNotNull('status')
                ->where('status', '!=', '')
                ->distinct()
                ->orderBy('status')
                ->pluck('status')
                ->map(fn ($value) => (string) $value)
                ->values(),
            'farm_types' => MktFarmSurvey::query()
                ->whereNotNull('farm_type')
                ->where('farm_type', '!=', '')
                ->distinct()
                ->orderBy('farm_type')
                ->pluck('farm_type')
                ->map(fn ($value) => (string) $value)
                ->values(),
            'zones' => $this->zoneOptions(),
            'visit_types' => FarmType::options(),
            'total_matched' => (clone $query)->count(),
        ];
    }

    /**
     * The expandable grid row's content: enough to answer the usual questions
     * without opening the detail page.
     *
     * @param  array{lat: float, lng: float}|null  $point
     * @return array<string, mixed>
     */
    private function detail(MktFarmSurvey $survey, string $employeeName, ?array $point): array
    {
        $photos = MarketingReportSupport::photos($survey->attachments);

        $fields = [
            'Farm type' => FarmType::label($survey->party?->visit_type),
            'Farm category' => (string) ($survey->farm_type ?: ($survey->party?->farm_type ?? '—')),
            'Survey type' => (string) ($survey->survey_type ?: '—'),
            'Survey date' => optional($survey->survey_date)->toDateString() ?? '—',
            'Employee' => $employeeName,
            'Farm' => (string) ($survey->party?->name ?: '—'),
            'Dealer' => (string) ($survey->dealerParty?->name ?: '—'),
            'Zone / territory' => trim(implode(' · ', array_filter([
                (string) ($survey->zone ?: ''),
                (string) ($survey->territory ?: ''),
            ]))) ?: '—',
            'Breed' => (string) ($survey->breed ?: '—'),
            'Age (days)' => $survey->age_days !== null ? (string) $survey->age_days : '—',
            'Quantity' => $survey->quantity !== null ? (string) $survey->quantity : '—',
            'Hatch date' => optional($survey->hatch_date)->toDateString() ?? '—',
            'Receiving date' => optional($survey->receiving_date)->toDateString() ?? '—',
            'Bird capacity' => $survey->bird_capacity !== null ? (string) $survey->bird_capacity : '—',
            'Current birds' => $survey->current_birds !== null ? (string) $survey->current_birds : '—',
            'Mortality' => $survey->mortality_percent !== null ? $survey->mortality_percent.'%' : '—',
            'Production' => $survey->production_percent !== null ? $survey->production_percent.'%' : '—',
            'FCR' => $survey->fcr !== null ? (string) $survey->fcr : '—',
            'Housing' => (string) ($survey->housing_type ?: '—'),
            'Disease reported' => $survey->disease_present ? 'Yes' : 'No',
        ];

        if (filled($survey->disease_details)) {
            $fields['Disease details'] = (string) $survey->disease_details;
        }
        if (filled($survey->recommendation)) {
            $fields['Recommendation'] = (string) $survey->recommendation;
        }
        if (filled($survey->notes)) {
            $fields['Notes'] = (string) $survey->notes;
        }
        if ($point !== null) {
            $fields['Coordinates'] = MarketingReportSupport::formatCoord($point['lat'], $point['lng']) ?: '—';
        }

        return [
            'fields' => $fields,
            // The drawer renders the same grouped list as the print page; adding
            // a field in one place is what keeps "view details" complete.
            'sections' => FarmVisitReportFields::sections($survey, $employeeName),
            'header' => FarmVisitReportFields::header($survey),
            'flat' => FarmVisitReportFields::flat($survey, $employeeName),
            'photos' => array_slice($photos, 0, 8),
            'photo_count' => count($photos),
            'href' => Route::has('reports.farms.visits.show')
                ? route('reports.farms.visits.show', $survey->id)
                : null,
            'print' => Route::has('reports.farms.visits.print')
                ? route('reports.farms.visits.print', $survey->id)
                : null,
            'maps' => $point !== null
                ? 'https://www.google.com/maps?q='.$point['lat'].','.$point['lng']
                : null,
        ];
    }

    /**
     * @param  array{
     *     date_from?: string,
     *     date_to?: string,
     *     market_id?: int,
     *     employee_id?: int,
     *     survey_type?: string,
     *     status?: string,
     *     farm_type?: string,
     *     visit_type?: string,
     *     zone?: string,
     *     geo?: string,
     *     q?: string
     * }  $filters
     */
    private function filteredQuery(array $filters, string $from, string $to): Builder
    {
        $query = MktFarmSurvey::query()
            ->whereDate('survey_date', '>=', $from)
            ->whereDate('survey_date', '<=', $to);

        $marketId = (int) ($filters['market_id'] ?? 0);
        if ($marketId > 0) {
            $query->whereHas('party', fn (Builder $party) => $party->where('market_id', $marketId));
        }

        $employeeId = (int) ($filters['employee_id'] ?? 0);
        if ($employeeId > 0) {
            $query->where('employee_id', $employeeId);
        }

        $surveyType = trim((string) ($filters['survey_type'] ?? ''));
        if ($surveyType !== '' && $surveyType !== 'all') {
            $query->where('survey_type', $surveyType);
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $farmType = trim((string) ($filters['farm_type'] ?? ''));
        if ($farmType !== '' && $farmType !== 'all') {
            $query->where('farm_type', $farmType);
        }

        $visitType = trim((string) ($filters['visit_type'] ?? ''));
        if ($visitType !== '' && $visitType !== 'all') {
            if ($visitType === 'none') {
                $query->whereHas('party', fn (Builder $party) => $party
                    ->where(fn (Builder $inner) => $inner->whereNull('visit_type')->orWhere('visit_type', '')));
            } elseif (FarmType::isValid($visitType)) {
                $query->whereHas('party', fn (Builder $party) => $party->where('visit_type', $visitType));
            }
        }

        $zone = trim((string) ($filters['zone'] ?? ''));
        if ($zone !== '' && $zone !== 'all') {
            $query->where(function (Builder $inner) use ($zone) {
                $inner->where('zone', $zone)
                    ->orWhereHas('party', fn (Builder $party) => $party->where('zone_name', $zone))
                    ->orWhereHas('visit', fn (Builder $visit) => $visit->where('zone_name', $zone));
            });
        }

        $geo = trim((string) ($filters['geo'] ?? ''));
        if ($geo === 'with') {
            $query->where(function (Builder $inner) {
                $inner->whereHas('visit', fn (Builder $visit) => $visit
                    ->where(fn (Builder $q) => $q->whereNotNull('check_in_lat')->where('check_in_lat', '!=', 0))
                    ->orWhere(fn (Builder $q) => $q->whereNotNull('check_out_lat')->where('check_out_lat', '!=', 0)))
                    ->orWhereHas('party', fn (Builder $party) => $party->whereNotNull('lat')->where('lat', '!=', 0));
            });
        } elseif ($geo === 'without') {
            $query->where(function (Builder $inner) {
                $inner->whereDoesntHave('visit', fn (Builder $visit) => $visit
                    ->whereNotNull('check_in_lat')->where('check_in_lat', '!=', 0)
                    ->orWhere(fn (Builder $q) => $q->whereNotNull('check_out_lat')->where('check_out_lat', '!=', 0)))
                    ->whereDoesntHave('party', fn (Builder $party) => $party->whereNotNull('lat')->where('lat', '!=', 0));
            });
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%'.$q.'%';
            $query->where(function (Builder $inner) use ($like) {
                $inner->where('breed', 'like', $like)
                    ->orWhere('farm_type', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('party', fn (Builder $party) => $party->where('name', 'like', $like))
                    ->orWhereHas('dealerParty', fn (Builder $party) => $party->where('name', 'like', $like));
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
     * Distinct zone names from the survey's own zone column plus related
     * party / visit zone names.
     *
     * @return Collection<int, string>
     */
    private function zoneOptions(): Collection
    {
        $surveyZones = MktFarmSurvey::query()
            ->whereNotNull('zone')
            ->where('zone', '!=', '')
            ->distinct()
            ->pluck('zone');

        $partyZones = MktParty::query()
            ->whereNotNull('zone_name')
            ->where('zone_name', '!=', '')
            ->distinct()
            ->pluck('zone_name');

        return $surveyZones
            ->concat($partyZones)
            ->map(fn ($value) => (string) $value)
            ->unique()
            ->sort()
            ->values();
    }
}
