<?php

namespace App\Services\Reports;

use App\Models\ErpDepartment;
use App\Models\ErpDesignation;
use App\Models\ErpEmployee;
use App\Models\ErpSector;
use App\Models\MobileLocationPing;
use Illuminate\Support\Collection;

/**
 * Resolves geo tracking filters (sector / department / designation / device)
 * against local ERP master data.
 *
 * mobile_location_pings has no foreign keys to erp_employees — its employee_id
 * stores the ERP pin (or erp_employee_id when the pin is empty) — so master-data
 * filters are applied by resolving the matching employees' identifiers first and
 * constraining the pings query with whereIn('employee_id', …).
 */
class GeoMasterDataFilterService
{
    /**
     * @param  array{sector_id?: int, department_id?: int, designation_id?: int}  $masterData
     * @return list<int>  matching pins and erp_employee_ids (both, since pings may store either)
     */
    public function matchingEmployeeIds(array $masterData): array
    {
        $sectorId = (int) ($masterData['sector_id'] ?? 0);
        $departmentId = (int) ($masterData['department_id'] ?? 0);
        $designationId = (int) ($masterData['designation_id'] ?? 0);

        if ($sectorId <= 0 && $departmentId <= 0 && $designationId <= 0) {
            return [];
        }

        $query = ErpEmployee::query()->select(['pin', 'erp_employee_id']);
        if ($sectorId > 0) {
            $query->where('sector_id', $sectorId);
        }
        if ($departmentId > 0) {
            $query->where('department_id', $departmentId);
        }
        if ($designationId > 0) {
            $query->where('designation_id', $designationId);
        }

        $ids = [];
        foreach ($query->get() as $employee) {
            $pin = (int) $employee->pin;
            if ($pin > 0) {
                $ids[] = $pin;
            }
            $erpEmployeeId = (int) $employee->erp_employee_id;
            if ($erpEmployeeId > 0) {
                $ids[] = $erpEmployeeId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array{sector_id?: int, department_id?: int, designation_id?: int}  $masterData
     */
    public function isActive(array $masterData): bool
    {
        return ((int) ($masterData['sector_id'] ?? 0)) > 0
            || ((int) ($masterData['department_id'] ?? 0)) > 0
            || ((int) ($masterData['designation_id'] ?? 0)) > 0;
    }

    /**
     * Sector filter options, carrying HRM's portable `sector_code` so the shared
     * combobox can label them `Name (code)`.
     *
     * @return Collection<int, ErpSector>
     */
    public function sectorOptions(): Collection
    {
        return ErpSector::query()->orderBy('name')->get(['id', 'sector_code', 'name']);
    }

    /**
     * @return Collection<int, ErpDepartment>
     */
    public function departmentOptions(): Collection
    {
        return ErpDepartment::query()->orderBy('name')->get(['id', 'name']);
    }

    /**
     * @return Collection<int, ErpDesignation>
     */
    public function designationOptions(?int $departmentId = null): Collection
    {
        return ErpDesignation::query()
            ->when($departmentId !== null && $departmentId > 0, fn ($query) => $query->where('department_id', $departmentId))
            ->orderBy('name')
            ->get(['id', 'name', 'department_id']);
    }

    /**
     * Distinct device ids seen in location pings. When master-data filters
     * (sector/department/designation) are active, only devices used by the
     * matching employees are offered. A selected device does not narrow this
     * list further (the device list is never filtered by itself).
     *
     * @param  array{sector_id?: int, department_id?: int, designation_id?: int, device_id?: string}  $masterData
     * @return Collection<int, string>
     */
    public function deviceOptions(array $masterData = []): Collection
    {
        $query = MobileLocationPing::query()
            ->whereNotNull('device_id')
            ->where('device_id', '!=', '');

        if ($this->isActive($masterData)) {
            $ids = $this->matchingEmployeeIds($masterData);
            $query->whereIn('employee_id', $ids === [] ? [0] : $ids);
        }

        return $query->distinct()
            ->orderBy('device_id')
            ->pluck('device_id')
            ->map(fn ($value) => (string) $value);
    }

    /**
     * Human-readable filter labels (e.g. "sector=Farm HQ") for summary chips.
     *
     * @param  array{sector_id?: int, department_id?: int, designation_id?: int}  $masterData
     * @return list<string>
     */
    public function labels(array $masterData): array
    {
        $labels = [];

        $sectorId = (int) ($masterData['sector_id'] ?? 0);
        if ($sectorId > 0) {
            $sector = ErpSector::query()->where('id', $sectorId)->first(['name', 'sector_code']);
            if ($sector !== null) {
                $labels[] = 'sector='.$this->sectorLabel($sector->name, $sector->sector_code);
            }
        }

        $departmentId = (int) ($masterData['department_id'] ?? 0);
        if ($departmentId > 0) {
            $name = ErpDepartment::query()->where('id', $departmentId)->value('name');
            if ($name !== null) {
                $labels[] = 'department='.(string) $name;
            }
        }

        $designationId = (int) ($masterData['designation_id'] ?? 0);
        if ($designationId > 0) {
            $name = ErpDesignation::query()->where('id', $designationId)->value('name');
            if ($name !== null) {
                $labels[] = 'designation='.(string) $name;
            }
        }

        return $labels;
    }

    /**
     * `Name (code)` for print/filter summaries; the name alone when the ERP has
     * not sent a sector code yet.
     */
    private function sectorLabel(string $name, mixed $code): string
    {
        if (is_numeric($code) && (int) $code > 0) {
            return $name.' ('.(int) $code.')';
        }

        return $name;
    }
}
