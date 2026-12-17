<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Marketing\MktFarmSurvey;
use App\Models\Marketing\MktMarket;
use App\Models\Marketing\MktVisit;
use App\Services\Geo\AddressNormalizer;
use App\Services\Reports\GeoMasterDataFilterService;
use App\Services\Reports\MarketingFarmSurveysReportQuery;
use App\Services\Reports\MarketingFieldReportQuery;
use App\Services\Reports\MarketingFollowupsReportQuery;
use App\Services\Reports\MarketingMarketsReportQuery;
use App\Services\Reports\MarketingPartiesReportQuery;
use App\Services\Reports\MarketingVisitsReportQuery;
use App\Services\Reports\UserLocationHistoryQuery;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ReportGridPrintController extends Controller
{
    private const PRINT_MAX_ROWS = 5000;

    public function marketVisits(Request $request): View
    {
        $filters = $this->filters($request, ['date_from', 'date_to', 'market_id', 'employee_id', 'status', 'visit_type', 'zone_id', 'geo', 'q']);
        $report = app(MarketingVisitsReportQuery::class)->build($filters, MarketingVisitsReportQuery::SCOPE_MARKET);

        $rows = $report['rows']->map(fn (array $row) => [
            $row['visit_date'],
            $row['visit_no'],
            $row['visit_type'],
            $row['employee_name'].' (#'.$row['employee_id'].')',
            $row['market_name'],
            $row['party_name'],
            $row['outcome'],
            $row['status'],
            $row['coords'],
            count($row['photos'] ?? []) ?: '—',
        ]);

        return $this->document(
            'Market Visits',
            'Full grid — market visit reports captured by Attandance_App',
            $this->marketVisitsSummary($filters),
            $report['total_matched'],
            ['Date', 'Visit No', 'Type', 'Employee', 'Market', 'Party', 'Outcome', 'Status', 'Coordinates', 'Photos'],
            $rows,
        );
    }

    public function farmVisits(Request $request): View
    {
        $filters = $this->filters($request, ['date_from', 'date_to', 'market_id', 'employee_id', 'survey_type', 'status', 'farm_type', 'visit_type', 'zone', 'geo', 'q']);
        $report = app(MarketingFarmSurveysReportQuery::class)->build($filters);

        $rows = $report['rows']->map(fn (array $row) => [
            $row['survey_date'],
            $row['employee_name'].' (#'.$row['employee_id'].')',
            $row['party_name'],
            $row['market_name'].($row['dealer_name'] !== '—' ? ' · '.$row['dealer_name'] : ''),
            $row['survey_type'],
            $row['visit_type'],
            $row['farm_type'],
            $row['summary'],
            $row['status'],
            $row['coords'],
            count($row['photos'] ?? []) ?: '—',
        ]);

        return $this->document(
            'Farm Visits',
            'Full grid — farm visit reports captured by Attandance_App',
            $this->farmVisitsSummary($filters),
            $report['total_matched'],
            ['Date', 'Employee', 'Farm', 'Market / Dealer', 'Survey', 'Farm type', 'Farm category', 'Summary', 'Status', 'Coordinates', 'Photos'],
            $rows,
        );
    }

    public function locationHistory(Request $request): View
    {
        $filters = $this->filters($request, ['date_from', 'date_to', 'time_from', 'time_to', 'employee_id', 'source', 'max_accuracy_m', 'q', 'sector_id', 'department_id', 'designation_id', 'device_id']);
        $report = app(UserLocationHistoryQuery::class)->build($filters);
        $normalizer = app(AddressNormalizer::class);

        $rows = $report['pings']->map(fn (array $row) => [
            $row['captured_at'],
            $row['employee_name'].' (#'.$row['employee_id'].')',
            ($row['sector_name'] ?? '—').(($row['sector_code'] ?? null) !== null ? ' ('.$row['sector_code'].')' : ''),
            $row['coords'],
            $row['accuracy_m'] !== null ? $row['accuracy_m'].' m' : '—',
            $this->addressCell($normalizer, $row),
            $row['source'],
            $row['device_id'],
        ]);

        $summary = collect([
            ($filters['date_from'] ?? '').' → '.($filters['date_to'] ?? ''),
            trim((string) ($filters['time_from'] ?? '')) !== '' ? 'from '.$filters['time_from'] : null,
            trim((string) ($filters['time_to'] ?? '')) !== '' ? 'until '.$filters['time_to'] : null,
            (int) ($filters['employee_id'] ?? 0) > 0 ? 'employee=#'.$filters['employee_id'] : 'all users',
            ($filters['source'] ?? 'all') !== 'all' ? 'source='.$filters['source'] : null,
            ...app(GeoMasterDataFilterService::class)->labels($filters),
            trim((string) ($filters['device_id'] ?? '')) !== '' ? 'device='.$filters['device_id'] : null,
            trim((string) ($filters['max_accuracy_m'] ?? '')) !== '' ? 'acc≤'.$filters['max_accuracy_m'].'m' : null,
            trim((string) ($filters['q'] ?? '')) !== '' ? 'q='.$filters['q'] : null,
        ])->filter()->implode(' · ');

        return $this->document(
            'Location History',
            'Full grid — user location trail captured by Attandance_App',
            $summary,
            $report['kpis']['total_matched'],
            ['Captured', 'User', 'Sector', 'Coordinates', 'Accuracy', 'Address', 'Source', 'Device'],
            $rows,
        );
    }

    public function dealerVisits(Request $request): View
    {
        $filters = $this->filters($request, ['date_from', 'date_to', 'market_id', 'employee_id', 'status', 'visit_type', 'q']);
        $report = app(MarketingVisitsReportQuery::class)->build($filters, MarketingVisitsReportQuery::SCOPE_DEALER);

        $rows = $report['rows']->map(fn (array $row) => [
            $row['visit_date'],
            $row['visit_no'],
            $row['visit_type'],
            $row['employee_name'].' (#'.$row['employee_id'].')',
            $row['party_name'],
            $row['market_name'],
            $row['check_in_at'],
            $row['check_out_at'],
            $row['outcome'],
            $row['status'],
            $row['coords'],
            count($row['photos'] ?? []) ?: '—',
        ]);

        return $this->document(
            'Dealer Visits',
            'Full grid — dealer visit reports captured by Attandance_App',
            $this->dealerVisitsSummary($filters),
            $report['total_matched'],
            ['Date', 'Visit No', 'Type', 'Employee', 'Dealer', 'Market', 'Check In', 'Check Out', 'Outcome', 'Status', 'Coordinates', 'Photos'],
            $rows,
        );
    }

    public function markets(Request $request): View
    {
        $filters = $this->filters($request, ['q', 'status', 'division', 'district', 'upazila', 'zone_id', 'employee_id']);
        $report = app(MarketingMarketsReportQuery::class)->build($filters);

        $rows = $report['rows']->map(fn (array $row) => [
            $row['name'],
            $row['code'],
            $row['division'],
            $row['district'],
            $row['upazila'],
            $row['zone_name'],
            $row['company_name'],
            ($row['sector_name'] ?? '—').(($row['sector_code'] ?? null) !== null ? ' ('.$row['sector_code'].')' : ''),
            $row['phone'],
            $row['owner_name'],
            $row['status'],
            $row['coords'],
            count($row['photos'] ?? []) ?: '—',
        ]);

        $summary = collect([
            trim((string) ($filters['q'] ?? '')) !== '' ? 'q='.$filters['q'] : null,
            ($filters['status'] ?? 'all') !== 'all' ? 'status='.$filters['status'] : null,
            trim((string) ($filters['division'] ?? '')) !== '' && ($filters['division'] ?? 'all') !== 'all' ? 'division='.$filters['division'] : null,
            trim((string) ($filters['district'] ?? '')) !== '' && ($filters['district'] ?? 'all') !== 'all' ? 'district='.$filters['district'] : null,
            trim((string) ($filters['upazila'] ?? '')) !== '' && ($filters['upazila'] ?? 'all') !== 'all' ? 'upazila='.$filters['upazila'] : null,
            (int) ($filters['zone_id'] ?? 0) > 0 ? 'zone=#'.$filters['zone_id'] : null,
            (int) ($filters['employee_id'] ?? 0) > 0 ? 'employee=#'.$filters['employee_id'] : null,
        ])->filter()->implode(' · ');

        return $this->document(
            'Markets',
            'Full grid — market master captured by Attandance_App',
            $summary,
            $report['kpis']['total'],
            ['Name', 'Code', 'Division', 'District', 'Upazila', 'Zone', 'Company', 'Sector', 'Phone', 'Owner', 'Status', 'Coordinates', 'Photos'],
            $rows,
        );
    }

    public function dealers(Request $request): View
    {
        $filters = $this->filters($request, ['q', 'status', 'market_id', 'employee_id', 'zone_id']);
        $report = app(MarketingPartiesReportQuery::class)->build($filters, ['dealer', 'outlet']);

        $rows = $report['rows']->map(fn (array $row) => [
            $row['name'],
            $row['phone'],
            $row['market_name'],
            $row['zone_name'],
            $row['company_name'],
            ($row['sector_name'] ?? '—').(($row['sector_code'] ?? null) !== null ? ' ('.$row['sector_code'].')' : ''),
            $row['owner_name'],
            $row['status'],
            $row['coords'],
            count($row['photos'] ?? []) ?: '—',
        ]);

        $summary = collect([
            trim((string) ($filters['q'] ?? '')) !== '' ? 'q='.$filters['q'] : null,
            ($filters['status'] ?? 'all') !== 'all' ? 'status='.$filters['status'] : null,
            (int) ($filters['market_id'] ?? 0) > 0 ? 'market=#'.$filters['market_id'] : null,
            (int) ($filters['employee_id'] ?? 0) > 0 ? 'employee=#'.$filters['employee_id'] : null,
            (int) ($filters['zone_id'] ?? 0) > 0 ? 'zone=#'.$filters['zone_id'] : null,
        ])->filter()->implode(' · ');

        return $this->document(
            'Dealers',
            'Full grid — dealer records captured by Attandance_App',
            $summary,
            $report['kpis']['total'],
            ['Name', 'Phone', 'Market', 'Zone', 'Company', 'Sector', 'Owner', 'Status', 'Coordinates', 'Photos'],
            $rows,
        );
    }

    public function farms(Request $request): View
    {
        $filters = $this->filters($request, ['q', 'status', 'market_id', 'employee_id', 'farm_type', 'visit_type', 'zone_id']);
        $report = app(MarketingPartiesReportQuery::class)->build($filters, ['farm', 'farmer']);

        $rows = $report['rows']->map(fn (array $row) => [
            $row['name'],
            $row['phone'],
            $row['market_name'],
            $row['zone_name'],
            $row['visit_type'],
            $row['farm_type'],
            $row['capacity'],
            $row['company_name'],
            ($row['sector_name'] ?? '—').(($row['sector_code'] ?? null) !== null ? ' ('.$row['sector_code'].')' : ''),
            $row['owner_name'],
            $row['status'],
            $row['coords'],
            count($row['photos'] ?? []) ?: '—',
        ]);

        $summary = collect([
            trim((string) ($filters['q'] ?? '')) !== '' ? 'q='.$filters['q'] : null,
            ($filters['status'] ?? 'all') !== 'all' ? 'status='.$filters['status'] : null,
            (int) ($filters['market_id'] ?? 0) > 0 ? 'market=#'.$filters['market_id'] : null,
            (int) ($filters['employee_id'] ?? 0) > 0 ? 'employee=#'.$filters['employee_id'] : null,
            ($filters['visit_type'] ?? 'all') !== 'all' ? 'farm_type='.$filters['visit_type'] : null,
            trim((string) ($filters['farm_type'] ?? '')) !== '' && ($filters['farm_type'] ?? 'all') !== 'all' ? 'category='.$filters['farm_type'] : null,
            (int) ($filters['zone_id'] ?? 0) > 0 ? 'zone=#'.$filters['zone_id'] : null,
        ])->filter()->implode(' · ');

        return $this->document(
            'Farms',
            'Full grid — farm records captured by Attandance_App',
            $summary,
            $report['kpis']['total'],
            ['Name', 'Phone', 'Market', 'Zone', 'Farm type', 'Farm category', 'Capacity', 'Company', 'Sector', 'Owner', 'Status', 'Coordinates', 'Photos'],
            $rows,
        );
    }

    public function marketingField(Request $request): View
    {
        $filters = $this->filters($request, ['date_from', 'date_to', 'market_id', 'party_type', 'employee_id']);
        $report = app(MarketingFieldReportQuery::class)->build($filters);

        $rows = collect($report['visits'])->map(fn (array $row) => [
            $row['visit_no'],
            $row['visit_date'],
            $row['employee_name'].' (#'.$row['employee_id'].')',
            $row['party_name'],
            $row['party_type'],
            $row['market_name'],
            $row['check_in_at'],
            $row['check_out_at'],
            $row['outcome'],
            $row['status'],
        ]);

        $summary = collect([
            ($filters['date_from'] ?? '').' → '.($filters['date_to'] ?? ''),
            (int) ($filters['market_id'] ?? 0) > 0 ? 'market=#'.$filters['market_id'] : null,
            trim((string) ($filters['party_type'] ?? '')) !== '' && ($filters['party_type'] ?? 'all') !== 'all' ? 'type='.$filters['party_type'] : null,
            (int) ($filters['employee_id'] ?? 0) > 0 ? 'employee=#'.$filters['employee_id'] : null,
        ])->filter()->implode(' · ');

        return $this->document(
            'Marketing Field',
            'Full grid — marketing field reports captured by Attandance_App',
            $summary,
            count($report['visits']),
            ['Visit No', 'Date', 'Employee', 'Party', 'Party Type', 'Market', 'Check In', 'Check Out', 'Outcome', 'Status'],
            $rows,
        );
    }

    public function followups(Request $request): View
    {
        $filters = $this->filters($request, ['date_from', 'date_to', 'employee_id', 'party_id', 'status', 'priority', 'q']);
        $report = app(MarketingFollowupsReportQuery::class)->build($filters);

        $rows = $report['rows']->map(fn (array $row) => [
            $row['due_date'],
            $row['title'],
            $row['party_name'],
            $row['party_type'],
            (isset($row['employee_id']) && (int) $row['employee_id'] > 0)
                ? $row['employee_name'].' (#'.$row['employee_id'].')'
                : $row['employee_name'],
            $row['assigned_name'],
            $row['priority'],
            $row['status'],
            count($row['photos'] ?? []) ?: '—',
        ]);

        $summary = collect([
            ($filters['date_from'] ?? '').' → '.($filters['date_to'] ?? ''),
            (int) ($filters['employee_id'] ?? 0) > 0 ? 'employee=#'.$filters['employee_id'] : null,
            (int) ($filters['party_id'] ?? 0) > 0 ? 'party=#'.$filters['party_id'] : null,
            ($filters['status'] ?? 'all') !== 'all' ? 'status='.$filters['status'] : null,
            ($filters['priority'] ?? 'all') !== 'all' ? 'priority='.$filters['priority'] : null,
            trim((string) ($filters['q'] ?? '')) !== '' ? 'q='.$filters['q'] : null,
        ])->filter()->implode(' · ');

        return $this->document(
            'Follow-ups',
            'Full grid — follow-up records captured by Attandance_App',
            $summary,
            $report['total_matched'],
            ['Due Date', 'Title', 'Party', 'Type', 'Employee', 'Assigned To', 'Priority', 'Status', 'Photos'],
            $rows,
        );
    }

    public function farmVisit(MktFarmSurvey $survey): View
    {
        return view('reports.farm-visit-report', [
            'survey' => $survey,
            'printedBy' => auth()->user()?->name ?? 'System',
            'printedAt' => Carbon::now()->format('d-m-Y H:i'),
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
        ]);
    }

    public function dealerVisit(MktVisit $visit): View
    {
        return view('reports.dealer-visit-report', [
            'visit' => $visit,
            'printedBy' => auth()->user()?->name ?? 'System',
            'printedAt' => Carbon::now()->format('d-m-Y H:i'),
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
        ]);
    }

    public function marketSurvey(MktMarket $market): View
    {
        return view('reports.market-survey-report', [
            'market' => $market,
            'printedBy' => auth()->user()?->name ?? 'System',
            'printedAt' => Carbon::now()->format('d-m-Y H:i'),
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
        ]);
    }

    private function dealerVisitsSummary(array $filters): string
    {
        return collect([
            ($filters['date_from'] ?? '').' → '.($filters['date_to'] ?? ''),
            (int) ($filters['market_id'] ?? 0) > 0 ? 'market=#'.$filters['market_id'] : null,
            (int) ($filters['employee_id'] ?? 0) > 0 ? 'employee=#'.$filters['employee_id'] : null,
            ($filters['status'] ?? 'all') !== 'all' ? 'status='.$filters['status'] : null,
            ($filters['visit_type'] ?? 'all') !== 'all' ? 'type='.$filters['visit_type'] : null,
            trim((string) ($filters['q'] ?? '')) !== '' ? 'q='.$filters['q'] : null,
        ])->filter()->implode(' · ');
    }

    private function marketVisitsSummary(array $filters): string
    {
        return collect([
            ($filters['date_from'] ?? '').' → '.($filters['date_to'] ?? ''),
            (int) ($filters['market_id'] ?? 0) > 0 ? 'market=#'.$filters['market_id'] : null,
            (int) ($filters['zone_id'] ?? 0) > 0 ? 'zone=#'.$filters['zone_id'] : null,
            (int) ($filters['employee_id'] ?? 0) > 0 ? 'employee=#'.$filters['employee_id'] : null,
            ($filters['status'] ?? 'all') !== 'all' ? 'status='.$filters['status'] : null,
            ($filters['visit_type'] ?? 'all') !== 'all' ? 'type='.$filters['visit_type'] : null,
            ($filters['geo'] ?? 'all') !== 'all' ? 'geo='.$filters['geo'] : null,
            trim((string) ($filters['q'] ?? '')) !== '' ? 'q='.$filters['q'] : null,
        ])->filter()->implode(' · ');
    }

    private function farmVisitsSummary(array $filters): string
    {
        return collect([
            ($filters['date_from'] ?? '').' → '.($filters['date_to'] ?? ''),
            (int) ($filters['market_id'] ?? 0) > 0 ? 'market=#'.$filters['market_id'] : null,
            ($filters['zone'] ?? 'all') !== 'all' ? 'zone='.$filters['zone'] : null,
            (int) ($filters['employee_id'] ?? 0) > 0 ? 'employee=#'.$filters['employee_id'] : null,
            ($filters['survey_type'] ?? 'all') !== 'all' ? 'type='.$filters['survey_type'] : null,
            ($filters['status'] ?? 'all') !== 'all' ? 'status='.$filters['status'] : null,
            ($filters['farm_type'] ?? 'all') !== 'all' ? 'category='.$filters['farm_type'] : null,
            ($filters['visit_type'] ?? 'all') !== 'all' ? 'farm_type='.$filters['visit_type'] : null,
            ($filters['geo'] ?? 'all') !== 'all' ? 'geo='.$filters['geo'] : null,
            trim((string) ($filters['q'] ?? '')) !== '' ? 'q='.$filters['q'] : null,
        ])->filter()->implode(' · ');
    }

    /**
     * Address cell for the printed grid.
     *
     * Report queries already expose a cleaned, display-only copy next to the
     * raw column; when a row only carries the raw value it is cleaned here so
     * a Plus Code, a geocoder placeholder ("location address", "Unnamed Road")
     * or a null never reaches paper.
     *
     * @param  array<string, mixed>  $row
     */
    private function addressCell(AddressNormalizer $normalizer, array $row, string $key = 'address'): string
    {
        if (array_key_exists($key.'_display', $row)) {
            $display = $row[$key.'_display'];

            return is_string($display) && trim($display) !== '' ? $display : '—';
        }

        $raw = $row[$key] ?? null;

        return $normalizer->clean(is_string($raw) ? $raw : null) ?? '—';
    }

    private function filters(Request $request, array $keys): array
    {
        $filters = [];
        foreach ($keys as $key) {
            $value = $request->query($key);
            if ($value !== null && trim((string) $value) !== '') {
                $filters[$key] = is_string($value) ? trim($value) : $value;
            }
        }
        $filters['max_rows'] = self::PRINT_MAX_ROWS;

        return $filters;
    }

    private function document(
        string $title,
        string $subtitle,
        string $filtersSummary,
        int $totalMatched,
        array $columns,
        Collection $rows,
    ): View {
        return view('reports.grid-document', [
            'title' => $title,
            'subtitle' => $subtitle,
            'filtersSummary' => $filtersSummary,
            'totalMatched' => $totalMatched,
            'columns' => $columns,
            'rows' => $rows,
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'printedBy' => auth()->user()?->name ?? 'System',
            'printedAt' => Carbon::now()->format('d-m-Y H:i'),
        ]);
    }
}
