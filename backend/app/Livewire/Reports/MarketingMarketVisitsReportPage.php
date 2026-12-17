<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\FiltersReportByEmployee;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\Marketing\MktVisit;
use App\Services\Reports\GoogleMapsKey;
use App\Services\Reports\MarketingVisitsReportQuery;
use App\Services\Reports\ReportCsvExporter;
use Illuminate\Support\Carbon;
use Livewire\Component;

class MarketingMarketVisitsReportPage extends Component
{
    use FiltersReportByEmployee;
    use InteractsWithAccessControl;

    public string $date_from = '';

    public string $date_to = '';

    public int $market_id = 0;

    public string $status = 'all';

    public string $visit_type = 'all';

    public int $zone_id = 0;

    public string $geo = 'all';

    public string $q = '';

    public function mount(): void
    {
        $this->authorizePermission('reports.markets.view');
        $this->date_from = Carbon::now()->subDays(13)->toDateString();
        $this->date_to = Carbon::now()->toDateString();
        $this->loadEmployeeFilterOptionsWithIds(
            MktVisit::query()
                ->where('employee_id', '>', 0)
                ->distinct()
                ->pluck('employee_id')
                ->all()
        );
    }

    public function applyFilters(): void
    {
        $this->authorizePermission('reports.markets.view');
    }

    public function clearFilter(string $key): void
    {
        $this->authorizePermission('reports.markets.view');

        match ($key) {
            'employee' => $this->clearEmployee(),
            'market' => $this->market_id = 0,
            'zone' => $this->zone_id = 0,
            'status' => $this->status = 'all',
            'visit_type' => $this->visit_type = 'all',
            'geo' => $this->geo = 'all',
            'q' => $this->q = '',
            default => null,
        };
    }

    public function clearFilters(): void
    {
        $this->authorizePermission('reports.markets.view');

        $this->market_id = 0;
        $this->zone_id = 0;
        $this->status = 'all';
        $this->visit_type = 'all';
        $this->geo = 'all';
        $this->q = '';
        $this->clearEmployee();
        $this->date_from = Carbon::now()->subDays(13)->toDateString();
        $this->date_to = Carbon::now()->toDateString();
    }

    protected function authorizeEmployeeFilter(): void
    {
        $this->authorizePermission('reports.markets.view');
    }

    public function exportCsv()
    {
        $this->authorizePermission('reports.markets.view');
        $report = app(MarketingVisitsReportQuery::class)->build($this->filters(), MarketingVisitsReportQuery::SCOPE_MARKET);

        return app(ReportCsvExporter::class)->download(
            'market-visits-report-'.$this->date_from.'-'.$this->date_to.'.csv',
            ['Visit No', 'Date', 'Employee', 'Party', 'Market', 'Type', 'Check In', 'Check Out', 'Outcome', 'Status', 'Coords'],
            $report['rows']->map(fn (array $row) => [
                $row['visit_no'],
                $row['visit_date'],
                $row['employee_name'],
                $row['party_name'],
                $row['market_name'],
                $row['visit_type'],
                $row['check_in_at'],
                $row['check_out_at'],
                $row['outcome'],
                $row['status'],
                $row['coords'],
            ])
        );
    }

    public function gridUrl(): string
    {
        return route('reports.markets.visits.grid', $this->filters());
    }

    public function render()
    {
        $this->authorizePermission('reports.markets.view');
        $report = app(MarketingVisitsReportQuery::class)->build($this->filters(), MarketingVisitsReportQuery::SCOPE_MARKET);

        return view('livewire.reports.marketing-market-visits-report-page', [
            'report' => $report,
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'mapPayload' => $report['map_points'],
            'googleMapsKey' => app(GoogleMapsKey::class)->get(),
            'gridUrl' => $this->gridUrl(),
        ])->layout('layouts.app', ['title' => 'Market Visits']);
    }

    /**
     * @return array{date_from: string, date_to: string, market_id: int, employee_id: int, status: string, visit_type: string, zone_id: int, geo: string, q: string}
     */
    private function filters(): array
    {
        return [
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'market_id' => $this->market_id,
            'employee_id' => $this->employee_id,
            'status' => $this->status,
            'visit_type' => $this->visit_type,
            'zone_id' => $this->zone_id,
            'geo' => $this->geo,
            'q' => $this->q,
        ];
    }
}
