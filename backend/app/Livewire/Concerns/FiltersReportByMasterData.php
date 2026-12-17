<?php

namespace App\Livewire\Concerns;

use App\Services\Reports\GeoMasterDataFilterService;

/**
 * Master-data filter state (sector / department / designation / device) shared by
 * the geo tracking report pages. Works alongside FiltersReportByEmployee — the
 * employee combobox narrows to employees matching the selected master data.
 *
 * Every filter is a typing-supported combobox: the *_search properties hold the
 * combobox text (the selected label, or whatever the user is typing) while the
 * *_id / device_id properties hold the filter actually applied to the report.
 */
trait FiltersReportByMasterData
{
    public int $sector_id = 0;

    public string $sector_search = '';

    public int $department_id = 0;

    public string $department_search = '';

    public int $designation_id = 0;

    public string $designation_search = '';

    public string $device_id = '';

    public string $device_search = '';

    /**
     * @return array{sector_id: int, department_id: int, designation_id: int, device_id: string}
     */
    protected function masterDataFilters(): array
    {
        return [
            'sector_id' => $this->sector_id,
            'department_id' => $this->department_id,
            'designation_id' => $this->designation_id,
            'device_id' => $this->device_id,
        ];
    }

    public function updatedSectorId(): void
    {
        $this->authorizeEmployeeFilter();
        $this->reloadEmployeeFilterOptions();
    }

    public function updatedDepartmentId(): void
    {
        $this->authorizeEmployeeFilter();
        $this->resetDesignationSelection();
        $this->reloadEmployeeFilterOptions();
    }

    public function updatedDesignationId(): void
    {
        $this->authorizeEmployeeFilter();
        $this->reloadEmployeeFilterOptions();
    }

    public function selectSector(int $sectorId, string $label): void
    {
        $this->authorizeEmployeeFilter();
        $this->sector_id = $sectorId;
        $this->sector_search = $label;
        $this->reloadEmployeeFilterOptions();
    }

    public function clearSector(): void
    {
        $this->authorizeEmployeeFilter();
        $this->sector_id = 0;
        $this->sector_search = '';
        $this->reloadEmployeeFilterOptions();
    }

    public function selectDepartment(int $departmentId, string $label): void
    {
        $this->authorizeEmployeeFilter();
        $this->department_id = $departmentId;
        $this->department_search = $label;
        $this->resetDesignationSelection();
        $this->reloadEmployeeFilterOptions();
    }

    public function clearDepartment(): void
    {
        $this->authorizeEmployeeFilter();
        $this->department_id = 0;
        $this->department_search = '';
        $this->reloadEmployeeFilterOptions();
    }

    public function selectDesignation(int $designationId, string $label): void
    {
        $this->authorizeEmployeeFilter();
        $this->designation_id = $designationId;
        $this->designation_search = $label;
        $this->reloadEmployeeFilterOptions();
    }

    public function clearDesignation(): void
    {
        $this->authorizeEmployeeFilter();
        $this->designation_id = 0;
        $this->designation_search = '';
        $this->reloadEmployeeFilterOptions();
    }

    public function selectDevice(string $deviceId, string $label): void
    {
        $this->authorizeEmployeeFilter();
        $this->device_id = $deviceId;
        $this->device_search = $label;
        $this->reloadEmployeeFilterOptions();
    }

    public function clearDevice(): void
    {
        $this->authorizeEmployeeFilter();
        $this->device_id = '';
        $this->device_search = '';
        $this->reloadEmployeeFilterOptions();
    }

    /**
     * Designations belong to departments — reset the selection when the
     * department changes so a stale designation from another department
     * cannot silently filter the report to zero rows.
     */
    private function resetDesignationSelection(): void
    {
        $this->designation_id = 0;
        $this->designation_search = '';
    }

    /**
     * Clear the selected device when the sector/department/designation narrows
     * the device list and the selection is no longer offered — keeps the
     * combobox label, the option list, and the report filter consistent.
     */
    protected function pruneInactiveDeviceSelection(): void
    {
        if ($this->device_id === '') {
            return;
        }

        $devices = app(GeoMasterDataFilterService::class)->deviceOptions($this->masterDataFilters());

        if (! $devices->contains($this->device_id)) {
            $this->device_id = '';
            $this->device_search = '';
        }
    }

    abstract protected function authorizeEmployeeFilter(): void;

    abstract protected function reloadEmployeeFilterOptions(): void;
}
