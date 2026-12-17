<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\FiltersReportByEmployee;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\Marketing\MktMarket;
use App\Services\Geo\AddressNormalizer;
use App\Services\Reports\MarketingMarketsReportQuery;
use App\Services\Reports\ReportCsvExporter;
use Illuminate\Support\Carbon;
use Livewire\Component;

class MarketingMarketsReportPage extends Component
{
    use FiltersReportByEmployee;
    use InteractsWithAccessControl;

    public string $q = '';

    public string $status = 'all';

    public string $division = 'all';

    public string $district = 'all';

    public string $upazila = 'all';

    /**
     * Zone filter. `0` means all.
     *
     * Brings the markets page to parity with the dealers and farms pages, which
     * have carried a zone filter since the marketing org master landed.
     */
    public int $zone_id = 0;

    public function mount(): void
    {
        $this->authorizePermission('reports.markets.view');
        $this->loadEmployeeFilterOptionsWithIds($this->knownEmployeeIds());
    }

    public function applyFilters(): void
    {
        $this->authorizePermission('reports.markets.view');
    }

    protected function authorizeEmployeeFilter(): void
    {
        $this->authorizePermission('reports.markets.view');
    }

    public function exportCsv()
    {
        $this->authorizePermission('reports.markets.view');
        $report = app(MarketingMarketsReportQuery::class)->build($this->filters());
        $normalizer = app(AddressNormalizer::class);

        return app(ReportCsvExporter::class)->download(
            'markets-report.csv',
            ['Name', 'Code', 'Division', 'District', 'Upazila', 'Union', 'Village', 'Zone', 'Company', 'Sector', 'Sector code', 'Phone', 'Address', 'Owner', 'Status', 'Lat', 'Lng'],
            $report['rows']->map(fn (array $row) => [
                $row['name'],
                $row['code'],
                $row['division'],
                $row['district'],
                $row['upazila'],
                $row['union'],
                $row['village'],
                $row['zone_name'],
                $row['company_name'],
                $row['sector_name'],
                $row['sector_code'],
                $row['phone'],
                $normalizer->clean($row['address']) ?? '',
                $row['owner_name'],
                $row['status'],
                $row['lat'],
                $row['lng'],
            ])
        );
    }

    public function gridUrl(): string
    {
        return route('reports.markets.grid', $this->filters());
    }

    public function render()
    {
        $this->authorizePermission('reports.markets.view');
        $report = app(MarketingMarketsReportQuery::class)->build($this->filters());

        return view('livewire.reports.marketing-markets-report-page', [
            'report' => $report,
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'gridUrl' => $this->gridUrl(),
        ])->layout('layouts.app', ['title' => 'Markets']);
    }

    /**
     * Every employee identifier present in the market data, so an employee with
     * a market is always selectable in the filter.
     *
     * @return list<int>
     */
    private function knownEmployeeIds(): array
    {
        return MktMarket::query()
            ->where('updated_by_employee_id', '>', 0)
            ->distinct()
            ->pluck('updated_by_employee_id')
            ->merge(
                MktMarket::query()
                    ->where('created_by_employee_id', '>', 0)
                    ->distinct()
                    ->pluck('created_by_employee_id')
            )
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array{q: string, status: string, division: string, district: string, upazila: string, zone_id: int, employee_id: int}
     */
    private function filters(): array
    {
        return [
            'q' => $this->q,
            'status' => $this->status,
            'division' => $this->division,
            'district' => $this->district,
            'upazila' => $this->upazila,
            'zone_id' => $this->zone_id,
            'employee_id' => $this->employee_id,
        ];
    }
}
