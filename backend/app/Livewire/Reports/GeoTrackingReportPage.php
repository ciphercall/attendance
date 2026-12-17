<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\FiltersReportByEmployee;
use App\Livewire\Concerns\FiltersReportByMasterData;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\MobileAppEndpointConfig;
use App\Services\Reports\GeoMasterDataFilterService;
use App\Services\Reports\GeoPresenceQuery;
use App\Services\Reports\GeoTrackingReportQuery;
use App\Services\Reports\ReportCsvExporter;
use Illuminate\Support\Carbon;
use Livewire\Attributes\On;
use Livewire\Component;

class GeoTrackingReportPage extends Component
{
    use FiltersReportByEmployee;
    use FiltersReportByMasterData;
    use InteractsWithAccessControl;

    public string $date_from = '';

    public string $date_to = '';

    public string $max_accuracy_m = '';

    public function mount(): void
    {
        $this->authorizePermission('reports.geo.view');
        $this->date_from = Carbon::now()->subDays(13)->toDateString();
        $this->date_to = Carbon::now()->toDateString();
        $this->loadEmployeeFilterOptions(app(GeoPresenceQuery::class)->employeeOptions());
    }

    public function applyFilters(): void
    {
        $this->authorizePermission('reports.geo.view');
    }

    protected function reloadEmployeeFilterOptions(): void
    {
        $this->pruneInactiveDeviceSelection();

        $this->loadEmployeeFilterOptions(
            app(GeoPresenceQuery::class)->employeeOptions($this->masterDataFilters())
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
            'accuracy' => $this->max_accuracy_m = '',
            default => null,
        };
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
        $this->max_accuracy_m = '';
        $this->date_from = Carbon::now()->subDays(13)->toDateString();
        $this->date_to = Carbon::now()->toDateString();

        $this->reloadEmployeeFilterOptions();
    }

    protected function authorizeEmployeeFilter(): void
    {
        $this->authorizePermission('reports.geo.view');
    }

    #[On('geo-select-employee')]
    public function onPresenceSelect(int $employeeId, string $label): void
    {
        $this->selectEmployee($employeeId, $label);
        $this->applyFilters();
    }

    public function exportCsv()
    {
        $this->authorizePermission('reports.geo.view');
        $report = app(GeoTrackingReportQuery::class)->build($this->filters());

        return app(ReportCsvExporter::class)->download(
            'geo-tracking-report-'.$this->date_from.'-'.$this->date_to.'.csv',
            ['ID', 'Employee ID', 'Employee', 'Lat', 'Lng', 'Accuracy (m)', 'Captured At', 'Address', 'Source', 'Device'],
            $report['pings']->map(fn (array $row) => [
                $row['id'],
                $row['employee_id'],
                $row['employee_name'],
                $row['lat'],
                $row['lng'],
                $row['accuracy_m'],
                $row['captured_at'],
                $row['address_display'] ?? app(\App\Services\Geo\AddressNormalizer::class)->clean($row['address'] ?? null),
                $row['source'],
                $row['device_id'],
            ])
        );
    }

    public function render()
    {
        $this->authorizePermission('reports.geo.view');
        $report = app(GeoTrackingReportQuery::class)->build($this->filters());
        $masterData = app(GeoMasterDataFilterService::class);

        return view('livewire.reports.geo-tracking-report-page', [
            'report' => $report,
            'generatedAt' => Carbon::now()->format('Y-m-d H:i'),
            'mapPayload' => $report['map_points'],
            'googleMapsKey' => $this->resolvedGoogleMapsKey(),
            'sectors' => $masterData->sectorOptions(),
            'departments' => $masterData->departmentOptions(),
            'designations' => $masterData->designationOptions(
                $this->department_id > 0 ? $this->department_id : null
            ),
            'devices' => $masterData->deviceOptions($this->masterDataFilters())
                ->map(fn (string $device) => ['id' => $device, 'name' => $device]),
        ])->layout('layouts.app', ['title' => 'Geo Tracking Report']);
    }

    private function resolvedGoogleMapsKey(): string
    {
        $fromEnv = trim((string) config('services.google.maps_key'));
        if ($fromEnv !== '') {
            return $fromEnv;
        }

        return trim((string) MobileAppEndpointConfig::query()
            ->where('key', 'web.google.maps_key')
            ->value('path_or_value'));
    }

    /**
     * @return array{
     *     date_from: string,
     *     date_to: string,
     *     employee_id: int,
     *     max_accuracy_m: string,
     *     sector_id: int,
     *     department_id: int,
     *     designation_id: int,
     *     device_id: string
     * }
     */
    private function filters(): array
    {
        return [
            'date_from' => $this->date_from,
            'date_to' => $this->date_to,
            'employee_id' => $this->employee_id,
            'max_accuracy_m' => $this->max_accuracy_m,
            'sector_id' => $this->sector_id,
            'department_id' => $this->department_id,
            'designation_id' => $this->designation_id,
            'device_id' => $this->device_id,
        ];
    }
}
