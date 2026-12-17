<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\FiltersReportByEmployee;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\Marketing\MktFarmSurvey;
use App\Services\Reports\GoogleMapsKey;
use App\Services\Reports\MarketingFarmSurveysReportQuery;
use App\Services\Reports\ReportCsvExporter;
use Illuminate\Support\Carbon;
use Livewire\Component;

class MarketingFarmVisitsReportPage extends Component
{
    use FiltersReportByEmployee;
    use InteractsWithAccessControl;

    /**
     * Rows rendered inline. The full set stays available through the grid/print
     * route; expanding a row only works inside this window.
     */
    private const INLINE_ROW_LIMIT = 120;

    public string $date_from = '';

    public string $date_to = '';

    public int $market_id = 0;

    public string $survey_type = 'all';

    public string $status = 'all';

    /**
     * "Farm category" in the UI — the survey-level broiler / layer / color value.
     */
    public string $farm_type = 'all';

    /**
     * "Farm type" in the UI — regular / model / other, resolved through the farm.
     */
    public string $visit_type = 'all';

    public string $zone = 'all';

    public string $geo = 'all';

    public string $q = '';

    /**
     * Grid rows whose expandable detail panel is open.
     *
     * @var list<int>
     */
    public array $expandedRows = [];

    public function mount(): void
    {
        $this->authorizePermission('reports.farms.view');
        $this->date_from = Carbon::now()->subDays(13)->toDateString();
        $this->date_to = Carbon::now()->toDateString();
        $this->loadEmployeeFilterOptionsWithIds(
            MktFarmSurvey::query()
                ->where('employee_id', '>', 0)
                ->distinct()
                ->pluck('employee_id')
                ->all()
        );
    }

    public function applyFilters(): void
    {
        $this->authorizePermission('reports.farms.view');
        $this->expandedRows = [];
    }

    public function toggleRow(int $id): void
    {
        $this->expandedRows = in_array($id, $this->expandedRows, true)
            ? array_values(array_diff($this->expandedRows, [$id]))
            : [...$this->expandedRows, $id];
    }

    public function clearFilter(string $key): void
    {
        $this->authorizePermission('reports.farms.view');

        match ($key) {
            'employee' => $this->clearEmployee(),
            'market' => $this->market_id = 0,
            'zone' => $this->zone = 'all',
            'survey_type' => $this->survey_type = 'all',
            'farm_type' => $this->farm_type = 'all',
            'visit_type' => $this->visit_type = 'all',
            'status' => $this->status = 'all',
            'geo' => $this->geo = 'all',
            'q' => $this->q = '',
            default => null,
        };

        $this->expandedRows = [];
    }

    public function clearFilters(): void
    {
        $this->authorizePermission('reports.farms.view');

        $this->market_id = 0;
        $this->zone = 'all';
        $this->survey_type = 'all';
        $this->farm_type = 'all';
        $this->visit_type = 'all';
        $this->status = 'all';
        $this->geo = 'all';
        $this->q = '';
        $this->clearEmployee();
        $this->date_from = Carbon::now()->subDays(13)->toDateString();
        $this->date_to = Carbon::now()->toDateString();
        $this->expandedRows = [];
    }

    protected function authorizeEmployeeFilter(): void
    {
        $this->authorizePermission('reports.farms.view');
    }

    public function exportCsv()
    {
        $this->authorizePermission('reports.farms.view');
        $report = app(MarketingFarmSurveysReportQuery::class)->build($this->filters());

        return app(ReportCsvExporter::class)->download(
            'farm-visits-report-'.$this->date_from.'-'.$this->date_to.'.csv',
            ['Date', 'Type', 'Employee', 'Farm', 'Dealer', 'Market', 'Farm type', 'Farm category', 'Summary', 'Status', 'Coords'],
            $report['rows']->map(fn (array $row) => [
                $row['survey_date'],
                $row['survey_type'],
                $row['employee_name'],
                $row['party_name'],
                $row['dealer_name'],
                $row['market_name'],
                $row['visit_type'],
                $row['farm_type'],
                $row['summary'],
                $row['status'],
                $row['coords'],
            ])
        );
    }

    public function gridUrl(): string
    {
        return route('reports.farms.visits.grid', $this->filters());
    }

    public function render()
    {
        $this->authorizePermission('reports.farms.view');
        $report = app(MarketingFarmSurveysReportQuery::class)->build($this->filters());

        return view('livewire.reports.marketing-farm-visits-report-page', [
            'report' => $report,
            'tableRows' => $report['rows']->take(self::INLINE_ROW_LIMIT),
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'mapPayload' => $report['map_points'],
            'googleMapsKey' => app(GoogleMapsKey::class)->get(),
            'gridUrl' => $this->gridUrl(),
        ])->layout('layouts.app', ['title' => 'Farm Visits']);
    }

    /**
     * @return array{date_from: string, date_to: string, market_id: int, employee_id: int, survey_type: string, status: string, farm_type: string, visit_type: string, zone: string, geo: string, q: string}
     */
    private function filters(): array
    {
        return [
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'market_id' => $this->market_id,
            'employee_id' => $this->employee_id,
            'survey_type' => $this->survey_type,
            'status' => $this->status,
            'farm_type' => $this->farm_type,
            'visit_type' => $this->visit_type,
            'zone' => $this->zone,
            'geo' => $this->geo,
            'q' => $this->q,
        ];
    }
}
