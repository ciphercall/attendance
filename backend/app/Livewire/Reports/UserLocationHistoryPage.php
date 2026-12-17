<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\FiltersReportByEmployee;
use App\Livewire\Concerns\FiltersReportByMasterData;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\MobileLocationPing;
use App\Services\Reports\GeoMasterDataFilterService;
use App\Services\Reports\GoogleMapsKey;
use App\Services\Reports\ReportCsvExporter;
use App\Services\Reports\UserLocationHistoryQuery;
use Illuminate\Support\Carbon;
use Livewire\Component;

class UserLocationHistoryPage extends Component
{
    use FiltersReportByEmployee;
    use FiltersReportByMasterData;
    use InteractsWithAccessControl;

    public string $date_from = '';

    public string $date_to = '';

    public string $time_from = '';

    public string $time_to = '';

    public string $source = 'all';

    public string $max_accuracy_m = '';

    public string $q = '';

    public function mount(): void
    {
        $this->authorizePermission('reports.geo.view');

        $today = Carbon::now()->toDateString();
        $this->date_from = $today;
        $this->date_to = $today;

        $this->loadEmployeeFilterOptionsWithIds($this->pingEmployeeIds());
    }

    public function applyFilters(): void
    {
        $this->authorizePermission('reports.geo.view');
    }

    protected function reloadEmployeeFilterOptions(): void
    {
        $this->pruneInactiveDeviceSelection();

        $this->loadEmployeeFilterOptionsWithIds(
            $this->pingEmployeeIds(),
            $this->masterDataFilters()
        );
    }

    public function clearFilter(string $key): void
    {
        $this->authorizePermission('reports.geo.view');

        match ($key) {
            'employee' => $this->clearEmployee(),
            'sector' => $this->clearSector(),
            'department' => $this->clearDepartment(),
            'designation' => $this->clearDesignation(),
            'device' => $this->clearDevice(),
            'time' => $this->clearTimeRange(),
            'source' => $this->source = 'all',
            'accuracy' => $this->max_accuracy_m = '',
            'q' => $this->q = '',
            default => null,
        };
    }

    public function clearTimeRange(): void
    {
        $this->time_from = '';
        $this->time_to = '';
    }

    public function clearFilters(): void
    {
        $this->authorizePermission('reports.geo.view');

        $this->sector_id = 0;
        $this->sector_search = '';
        $this->department_id = 0;
        $this->department_search = '';
        $this->designation_id = 0;
        $this->designation_search = '';
        $this->device_id = '';
        $this->device_search = '';
        $this->clearEmployee();
        $this->clearTimeRange();
        $this->source = 'all';
        $this->max_accuracy_m = '';
        $this->q = '';

        $today = Carbon::now()->toDateString();
        $this->date_from = $today;
        $this->date_to = $today;

        $this->reloadEmployeeFilterOptions();
    }

    /**
     * @return list<int>
     */
    private function pingEmployeeIds(): array
    {
        return MobileLocationPing::query()
            ->where('employee_id', '>', 0)
            ->distinct()
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return [
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'time_from' => $this->time_from,
            'time_to' => $this->time_to,
            'employee_id' => $this->employee_id,
            'source' => $this->source,
            'max_accuracy_m' => $this->max_accuracy_m,
            'q' => $this->q,
            'sector_id' => $this->sector_id,
            'department_id' => $this->department_id,
            'designation_id' => $this->designation_id,
            'device_id' => $this->device_id,
        ];
    }

    public function gridUrl(): string
    {
        return route('reports.location-history.grid', $this->filters());
    }

    public function exportCsv(ReportCsvExporter $exporter)
    {
        $this->authorizePermission('reports.geo.view');
        $report = app(UserLocationHistoryQuery::class)->build($this->filters());

        $rows = $report['pings']->map(fn (array $row) => [
            $row['id'],
            $row['captured_at'],
            $row['employee_id'],
            $row['employee_name'],
            $row['sector_name'] ?? '',
            $row['sector_code'] ?? '',
            $row['lat'],
            $row['lng'],
            $row['accuracy_m'],
            $row['address_display'] ?? app(\App\Services\Geo\AddressNormalizer::class)->clean($row['address'] ?? null),
            $row['source'],
            $row['device_id'],
        ])->all();

        return $exporter->download(
            'user-location-history-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Captured At', 'Employee ID', 'Employee', 'Sector', 'Sector Code', 'Lat', 'Lng', 'Accuracy (m)', 'Address', 'Source', 'Device'],
            $rows,
        );
    }

    public function render(GoogleMapsKey $mapsKey)
    {
        $this->authorizePermission('reports.geo.view');

        $report = app(UserLocationHistoryQuery::class)->build($this->filters());
        $masterData = app(GeoMasterDataFilterService::class);

        return view('livewire.reports.user-location-history-page', [
            'report' => $report,
            'googleMapsKey' => $mapsKey->get(),
            'mapPayload' => $report['trail'],
            'gridUrl' => $this->gridUrl(),
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'sectors' => $masterData->sectorOptions(),
            'departments' => $masterData->departmentOptions(),
            'designations' => $masterData->designationOptions(
                $this->department_id > 0 ? $this->department_id : null
            ),
            'devices' => $masterData->deviceOptions($this->masterDataFilters())
                ->map(fn (string $device) => ['id' => $device, 'name' => $device]),
        ])->layout('layouts.app', ['title' => 'Location History']);
    }

    protected function authorizeEmployeeFilter(): void
    {
        $this->authorizePermission('reports.geo.view');
    }
}
