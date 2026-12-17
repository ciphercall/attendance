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

class MarketingDealersReportPage extends Component
{
    use FiltersReportByEmployee;
    use InteractsWithAccessControl;

    public string $q = '';

    public string $status = 'all';

    public int $market_id = 0;

    /**
     * Zone filter. `0` means all.
     *
     * New since the marketing org master: before it, `zone_id` was an opaque
     * integer with nothing to resolve it against, so there was nothing to offer
     * in a dropdown.
     */
    public int $zone_id = 0;

    public function mount(): void
    {
        $this->authorizePermission('reports.dealers.view');
        $this->loadEmployeeFilterOptionsWithIds($this->knownEmployeeIds());
    }

    public function applyFilters(): void
    {
        $this->authorizePermission('reports.dealers.view');
    }

    protected function authorizeEmployeeFilter(): void
    {
        $this->authorizePermission('reports.dealers.view');
    }

    public function exportCsv()
    {
        $this->authorizePermission('reports.dealers.view');
        $report = app(MarketingPartiesReportQuery::class)->build($this->filters(), ['dealer']);
        $normalizer = app(AddressNormalizer::class);

        return app(ReportCsvExporter::class)->download(
            'dealers-report.csv',
            ['Name', 'Trade name', 'Phone', 'Contact', 'Market', 'Zone', 'Company', 'Sector', 'Sector code', 'Status', 'Owner', 'Address', 'Lat', 'Lng'],
            $report['rows']->map(fn (array $row) => [
                $row['name'],
                $row['trade_name'],
                $row['phone'],
                $row['contact_person'],
                $row['market_name'],
                $row['zone_name'],
                $row['company_name'],
                $row['sector_name'],
                $row['sector_code'],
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
        return route('reports.dealers.grid', $this->filters());
    }

    public function render()
    {
        $this->authorizePermission('reports.dealers.view');
        $report = app(MarketingPartiesReportQuery::class)->build($this->filters(), ['dealer']);

        return view('livewire.reports.marketing-dealers-report-page', [
            'report' => $report,
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'gridUrl' => $this->gridUrl(),
        ])->layout('layouts.app', ['title' => 'Dealers']);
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
     * @return array{q: string, status: string, market_id: int, zone_id: int, employee_id: int}
     */
    private function filters(): array
    {
        return [
            'q' => $this->q,
            'status' => $this->status,
            'market_id' => $this->market_id,
            'zone_id' => $this->zone_id,
            'employee_id' => $this->employee_id,
        ];
    }
}
