<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\FiltersReportByEmployee;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\Marketing\MktVisit;
use App\Services\Reports\MarketingFieldReportQuery;
use App\Services\Reports\ReportCsvExporter;
use Illuminate\Support\Carbon;
use Livewire\Component;

class MarketingFieldReportPage extends Component
{
    use FiltersReportByEmployee;
    use InteractsWithAccessControl;

    public string $date_from = '';

    public string $date_to = '';

    public int $market_id = 0;

    public string $party_type = 'all';

    public function mount(): void
    {
        $this->authorizePermission('reports.marketing.view');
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
        $this->authorizePermission('reports.marketing.view');
    }

    protected function authorizeEmployeeFilter(): void
    {
        $this->authorizePermission('reports.marketing.view');
    }

    public function exportCsv()
    {
        $this->authorizePermission('reports.marketing.view');
        $report = app(MarketingFieldReportQuery::class)->build($this->filters());

        return app(ReportCsvExporter::class)->download(
            'marketing-field-report-'.$this->date_from.'-'.$this->date_to.'.csv',
            ['Visit No', 'Date', 'Employee', 'Party', 'Party Type', 'Market', 'Check In', 'Check Out', 'Outcome', 'Status'],
            $report['visits']->map(fn (array $row) => [
                $row['visit_no'],
                $row['visit_date'],
                $row['employee_name'],
                $row['party_name'],
                $row['party_type'],
                $row['market_name'],
                $row['check_in_at'],
                $row['check_out_at'],
                $row['outcome'],
                $row['status'],
            ])
        );
    }

    public function gridUrl(): string
    {
        return route('reports.marketing.grid', $this->filters());
    }

    public function render()
    {
        $this->authorizePermission('reports.marketing.view');
        $report = app(MarketingFieldReportQuery::class)->build($this->filters());

        return view('livewire.reports.marketing-field-report-page', [
            'report' => $report,
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'chartPayload' => [
                'visitsOverTime' => $report['visits_over_time'],
                'outcomes' => $report['outcomes'],
            ],
            'gridUrl' => $this->gridUrl(),
        ])->layout('layouts.app', ['title' => 'Marketing Field Report']);
    }

    /**
     * @return array{date_from: string, date_to: string, market_id: int, party_type: string, employee_id: int}
     */
    private function filters(): array
    {
        return [
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'market_id' => $this->market_id,
            'party_type' => $this->party_type,
            'employee_id' => $this->employee_id,
        ];
    }
}
