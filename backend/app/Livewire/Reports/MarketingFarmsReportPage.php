<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\FiltersReportByEmployee;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\Marketing\MktParty;
use App\Services\Geo\AddressNormalizer;
use App\Services\Reports\MarketingPartiesReportQuery;
use App\Services\Reports\ReportCsvExporter;
use Illuminate\Support\Carbon;
use Livewire\Component;

class MarketingFarmsReportPage extends Component
{
    use FiltersReportByEmployee;
    use InteractsWithAccessControl;

    public string $q = '';

    public string $status = 'all';

    public int $market_id = 0;

    /**
     * "Farm category" in the UI — the broiler / layer / color column.
     */
    public string $farm_type = 'all';

    /**
     * "Farm type" in the UI — regular / model / other. Stored on
     * `mkt_parties.visit_type`.
     */
    public string $visit_type = 'all';

    /**
     * Zone filter. `0` means all. See MarketingDealersReportPage::$zone_id.
     */
    public int $zone_id = 0;

    /**
     * Grid rows whose expandable detail panel is open.
     *
     * @var list<int>
     */
    public array $expandedRows = [];

    public function mount(): void
    {
        $this->authorizePermission('reports.farms.view');
        $this->loadEmployeeFilterOptionsWithIds($this->knownEmployeeIds());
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
            'zone' => $this->zone_id = 0,
            'farm_type' => $this->farm_type = 'all',
            'visit_type' => $this->visit_type = 'all',
            'status' => $this->status = 'all',
            'q' => $this->q = '',
            default => null,
        };

        $this->expandedRows = [];
    }

    public function clearFilters(): void
    {
        $this->authorizePermission('reports.farms.view');

        $this->q = '';
        $this->status = 'all';
        $this->market_id = 0;
        $this->zone_id = 0;
        $this->farm_type = 'all';
        $this->visit_type = 'all';
        $this->clearEmployee();
        $this->expandedRows = [];
    }

    protected function authorizeEmployeeFilter(): void
    {
        $this->authorizePermission('reports.farms.view');
    }

    public function exportCsv()
    {
        $this->authorizePermission('reports.farms.view');
        $report = app(MarketingPartiesReportQuery::class)->build($this->filters(), ['farm', 'farmer']);
        $normalizer = app(AddressNormalizer::class);

        return app(ReportCsvExporter::class)->download(
            'farms-report.csv',
            ['Name', 'Phone', 'Contact', 'Market', 'Zone', 'Company', 'Sector', 'Sector code', 'Farm type', 'Farm category', 'Capacity', 'Status', 'Owner', 'Address', 'Lat', 'Lng'],
            $report['rows']->map(fn (array $row) => [
                $row['name'],
                $row['phone'],
                $row['contact_person'],
                $row['market_name'],
                $row['zone_name'],
                $row['company_name'],
                $row['sector_name'],
                $row['sector_code'],
                $row['visit_type'],
                $row['farm_type'],
                $row['capacity'],
                $row['status'],
                $row['owner_name'],
                $normalizer->clean($row['address']) ?? '',
                $row['lat'],
                $row['lng'],
            ])
        );
    }

    public function gridUrl(): string
    {
        return route('reports.farms.grid', $this->filters());
    }

    public function render()
    {
        $this->authorizePermission('reports.farms.view');
        $report = app(MarketingPartiesReportQuery::class)->build($this->filters(), ['farm', 'farmer']);

        return view('livewire.reports.marketing-farms-report-page', [
            'report' => $report,
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'gridUrl' => $this->gridUrl(),
        ])->layout('layouts.app', ['title' => 'Farms']);
    }

    /**
     * @return list<int>
     */
    private function knownEmployeeIds(): array
    {
        return MktParty::query()
            ->where('owner_employee_id', '>', 0)
            ->distinct()
            ->pluck('owner_employee_id')
            ->merge(
                MktParty::query()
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
     * @return array{q: string, status: string, market_id: int, zone_id: int, employee_id: int, farm_type: string, visit_type: string}
     */
    private function filters(): array
    {
        return [
            'q' => $this->q,
            'status' => $this->status,
            'market_id' => $this->market_id,
            'zone_id' => $this->zone_id,
            'employee_id' => $this->employee_id,
            'farm_type' => $this->farm_type,
            'visit_type' => $this->visit_type,
        ];
    }
}
