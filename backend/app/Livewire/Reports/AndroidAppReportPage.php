<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\FiltersReportByEmployee;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceRequest;
use App\Models\ErpSector;
use App\Services\Reports\AndroidAppReportQuery;
use App\Services\Reports\ReportCsvExporter;
use Illuminate\Support\Carbon;
use Livewire\Component;

class AndroidAppReportPage extends Component
{
    use FiltersReportByEmployee;
    use InteractsWithAccessControl;

    public string $date_from = '';

    public string $date_to = '';

    public int $sector_id = 0;

    public string $device_identifier = '';

    public function mount(): void
    {
        $this->authorizePermission('reports.android.view');
        $this->date_from = Carbon::now()->subDays(13)->toDateString();
        $this->date_to = Carbon::now()->toDateString();
        $this->loadEmployeeFilterOptionsWithIds(
            AttendanceRequest::query()
                ->where('employee_id', '>', 0)
                ->distinct()
                ->pluck('employee_id')
                ->all()
        );
    }

    public function applyFilters(): void
    {
        $this->authorizePermission('reports.android.view');
    }

    protected function authorizeEmployeeFilter(): void
    {
        $this->authorizePermission('reports.android.view');
    }

    public function exportCsv()
    {
        $this->authorizePermission('reports.android.view');
        $report = app(AndroidAppReportQuery::class)->build($this->filters());

        return app(ReportCsvExporter::class)->download(
            'android-app-report-'.$this->date_from.'-'.$this->date_to.'.csv',
            ['ID', 'Employee ID', 'Employee', 'Sector', 'Sector Code', 'Date', 'In', 'Out', 'Device', 'Face Verified', 'Has Geo', 'Status', 'Address'],
            $report['punch_rows']->map(fn (array $row) => [
                $row['id'],
                $row['employee_id'],
                $row['employee_name'],
                $row['sector_name'],
                $row['sector_code'],
                $row['request_date'],
                $row['in_time'],
                $row['out_time'],
                $row['device_identifier'],
                $row['face_verified'] ? 'yes' : 'no',
                $row['has_geo'] ? 'yes' : 'no',
                $row['status'],
                $row['address_display'] ?? app(\App\Services\Geo\AddressNormalizer::class)->clean($row['address'] ?? null),
            ])
        );
    }

    public function render()
    {
        $this->authorizePermission('reports.android.view');
        $report = app(AndroidAppReportQuery::class)->build($this->filters());
        $sectors = ErpSector::query()->orderBy('name')->get(\App\Support\ErpSectorColumns::forSelect());

        return view('livewire.reports.android-app-report-page', [
            'report' => $report,
            'sectors' => $sectors,
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'chartPayload' => [
                'byHour' => $report['by_hour'],
                'faceTrend' => $report['face_trend'],
                'topDevices' => $report['top_devices'],
            ],
        ])->layout('layouts.app', ['title' => 'Android App Analytics']);
    }

    /**
     * @return array{date_from: string, date_to: string, sector_id: int, employee_id: int, device_identifier: string}
     */
    private function filters(): array
    {
        return [
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'sector_id' => $this->sector_id,
            'employee_id' => $this->employee_id,
            'device_identifier' => $this->device_identifier,
        ];
    }
}
