<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\FiltersReportByEmployee;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceRequest;
use App\Models\ErpSector;
use App\Services\Reports\AttendanceReportQuery;
use App\Services\Reports\ReportCsvExporter;
use Illuminate\Support\Carbon;
use Livewire\Component;

class AttendanceReportPage extends Component
{
    use FiltersReportByEmployee;
    use InteractsWithAccessControl;

    public string $date_from = '';

    public string $date_to = '';

    public int $sector_id = 0;

    public string $status = 'all';

    public string $device_type = 'all';

    public function mount(): void
    {
        $this->authorizeReport();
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
        $this->authorizeReport();
    }

    protected function authorizeEmployeeFilter(): void
    {
        $this->authorizeReport();
    }

    public function exportCsv()
    {
        $this->authorizeReport();
        $report = app(AttendanceReportQuery::class)->build($this->filters());

        return app(ReportCsvExporter::class)->download(
            'attendance-report-'.$this->date_from.'-'.$this->date_to.'.csv',
            ['ID', 'Employee ID', 'Employee', 'Sector', 'Sector Code', 'Date', 'In', 'Out', 'Status', 'Device Type', 'Device', 'Face Verified', 'Address'],
            $report['rows']->map(fn (array $row) => [
                $row['id'],
                $row['employee_id'],
                $row['employee_name'],
                $row['sector_name'],
                $row['sector_code'],
                $row['request_date'],
                $row['in_time'],
                $row['out_time'],
                $row['status'],
                $row['device_type'],
                $row['device_identifier'],
                $row['face_verified'] ? 'yes' : 'no',
                $row['address_display'] ?? app(\App\Services\Geo\AddressNormalizer::class)->clean($row['address'] ?? null),
            ])
        );
    }

    public function render()
    {
        $this->authorizeReport();

        $report = app(AttendanceReportQuery::class)->build($this->filters());
        $sectors = ErpSector::query()->orderBy('name')->get(\App\Support\ErpSectorColumns::forSelect());

        return view('livewire.reports.attendance-report-page', [
            'report' => $report,
            'sectors' => $sectors,
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'chartPayload' => [
                'daily' => $report['daily'],
                'device' => $report['device_breakdown'],
            ],
        ])->layout('layouts.app', ['title' => 'Attendance Report']);
    }

    /**
     * @return array{date_from: string, date_to: string, sector_id: int, employee_id: int, status: string, device_type: string}
     */
    private function filters(): array
    {
        return [
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'sector_id' => $this->sector_id,
            'employee_id' => $this->employee_id,
            'status' => $this->status,
            'device_type' => $this->device_type,
        ];
    }

    private function authorizeReport(): void
    {
        if ($this->canPermission('reports.attendance.view') || $this->canPermission('attendance.requests.view')) {
            return;
        }

        $this->authorizePermission('reports.attendance.view');
    }
}
