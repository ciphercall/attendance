<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\FiltersReportByEmployee;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\Marketing\MktFollowup;
use App\Services\Reports\MarketingFollowupsReportQuery;
use App\Services\Reports\ReportCsvExporter;
use Illuminate\Support\Carbon;
use Livewire\Component;

class MarketingFollowupsReportPage extends Component
{
    use FiltersReportByEmployee;
    use InteractsWithAccessControl;

    public string $date_from = '';

    public string $date_to = '';

    public int $party_id = 0;

    public string $status = 'all';

    public string $priority = 'all';

    public string $q = '';

    public function mount(): void
    {
        $this->authorizePermission('reports.marketing.view');
        $this->date_from = Carbon::now()->subDays(13)->toDateString();
        $this->date_to = Carbon::now()->toDateString();
        $this->loadEmployeeFilterOptionsWithIds(
            MktFollowup::query()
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

    public function clearFilter(string $key): void
    {
        $this->authorizePermission('reports.marketing.view');

        match ($key) {
            'employee' => $this->clearEmployee(),
            'party' => $this->party_id = 0,
            'status' => $this->status = 'all',
            'priority' => $this->priority = 'all',
            'q' => $this->q = '',
            default => null,
        };
    }

    public function clearFilters(): void
    {
        $this->authorizePermission('reports.marketing.view');

        $this->party_id = 0;
        $this->status = 'all';
        $this->priority = 'all';
        $this->q = '';
        $this->clearEmployee();
        $this->date_from = Carbon::now()->subDays(13)->toDateString();
        $this->date_to = Carbon::now()->toDateString();
    }

    protected function authorizeEmployeeFilter(): void
    {
        $this->authorizePermission('reports.marketing.view');
    }

    public function exportCsv()
    {
        $this->authorizePermission('reports.marketing.view');
        $report = app(MarketingFollowupsReportQuery::class)->build($this->filters());

        return app(ReportCsvExporter::class)->download(
            'followups-report-'.$this->date_from.'-'.$this->date_to.'.csv',
            ['Due Date', 'Title', 'Party', 'Type', 'Employee', 'Assigned To', 'Priority', 'Status', 'Photos'],
            $report['rows']->map(fn (array $row) => [
                $row['due_date'],
                $row['title'],
                $row['party_name'],
                $row['party_type'],
                $row['employee_name'],
                $row['assigned_name'],
                $row['priority'],
                $row['status'],
                implode(', ', array_column($row['photos'], 'url')),
            ])
        );
    }

    public function gridUrl(): string
    {
        return route('reports.followups.grid', $this->filters());
    }

    public function render()
    {
        $this->authorizePermission('reports.marketing.view');
        $report = app(MarketingFollowupsReportQuery::class)->build($this->filters());

        return view('livewire.reports.marketing-followups-report-page', [
            'report' => $report,
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'gridUrl' => $this->gridUrl(),
        ])->layout('layouts.app', ['title' => 'Follow-ups']);
    }

    /**
     * @return array{date_from: string, date_to: string, employee_id: int, party_id: int, status: string, priority: string, q: string}
     */
    private function filters(): array
    {
        return [
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'employee_id' => $this->employee_id,
            'party_id' => $this->party_id,
            'status' => $this->status,
            'priority' => $this->priority,
            'q' => $this->q,
        ];
    }
}