<?php

namespace App\Services\Reports;

use App\Models\ErpEmployee;
use App\Models\MobileLocationPing;
use App\Services\Erp\ErpLocalMasterDataReader;
use Illuminate\Database\Eloquent\Builder;

class ReportEmployeeOptions
{
    public function __construct(private ErpLocalMasterDataReader $localMaster) {}

    /**
     * Searchable combobox rows from local erp_employees.
     *
     * Options are keyed by the employee identifier used in report data rows
     * (pin when present, otherwise erp_employee_id) so anything that can appear
     * in an activity grid is selectable here too.
     *
     * @param  list<int>  $extraPins  identifiers to include even when missing from master data
     * @param  array{sector_id?: int, department_id?: int, designation_id?: int, device_id?: string}|null  $masterData  when any id is set, options narrow to employees of that sector/department/designation (or with pings from that device); extra pins are kept only when they belong to a matching employee
     * @return list<array{id: int, name: string, pin: int, label: string, designation: string, search: string}>
     */
    public function all(array $extraPins = [], ?array $masterData = null): array
    {
        $masterData = $masterData ?? [];
        $sectorId = (int) ($masterData['sector_id'] ?? 0);
        $departmentId = (int) ($masterData['department_id'] ?? 0);
        $designationId = (int) ($masterData['designation_id'] ?? 0);
        $deviceId = trim((string) ($masterData['device_id'] ?? ''));
        $filterByMasterData = $sectorId > 0 || $departmentId > 0 || $designationId > 0;
        $filterByDevice = $deviceId !== '';
        $isFiltering = $filterByMasterData || $filterByDevice;

        $fromMaster = $this->applyMasterDataConstraints(ErpEmployee::query(), $masterData)
            ->orderBy('name')
            ->get(['erp_employee_id', 'pin', 'name', 'designation_name']);

        $options = [];
        foreach ($fromMaster as $employee) {
            $pin = (int) ($employee->pin ?? 0);
            $key = $pin > 0 ? $pin : (int) $employee->erp_employee_id;
            if ($key <= 0 || isset($options[$key])) {
                continue;
            }
            $options[$key] = $this->row(
                $key,
                trim((string) ($employee->name ?? '')) ?: "Employee #{$key}",
                (string) ($employee->designation_name ?? ''),
            );
        }

        $missing = [];
        foreach ($extraPins as $pin) {
            $pin = (int) $pin;
            if ($pin > 0 && ! isset($options[$pin])) {
                $missing[] = $pin;
            }
        }

        if ($isFiltering && $missing !== []) {
            // Keep only identifiers that belong to an employee matching the
            // selected sector/department/designation (or with pings from
            // the selected device), so the combobox never offers employees
            // outside the filtered scope.
            $allowed = $this->applyMasterDataConstraints(ErpEmployee::query(), $masterData)
                ->where(fn (Builder $query) => $query
                    ->whereIn('pin', $missing)
                    ->orWhereIn('erp_employee_id', $missing))
                ->get(['pin', 'erp_employee_id']);

            $allowedIds = [];
            foreach ($allowed as $employee) {
                $pin = (int) $employee->pin;
                if ($pin > 0) {
                    $allowedIds[] = $pin;
                }
                $erpEmployeeId = (int) $employee->erp_employee_id;
                if ($erpEmployeeId > 0) {
                    $allowedIds[] = $erpEmployeeId;
                }
            }

            $missing = array_values(array_intersect($missing, $allowedIds));
        }

        if ($missing !== []) {
            $profiles = $this->localMaster->profilesByPins($missing);
            foreach (array_unique($missing) as $pin) {
                $profile = $profiles[$pin] ?? null;
                $name = trim((string) ($profile['name'] ?? ''));
                $options[$pin] = $this->row(
                    $pin,
                    $name !== '' ? $name : "Employee #{$pin}",
                    (string) ($profile['designation'] ?? ''),
                );
            }
        }

        $options = array_values($options);
        usort($options, fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']));

        return $options;
    }

    /**
     * Constrain an erp_employees query to the selected sector / department /
     * designation and, when a device is selected, to the employees that have
     * location pings from that device.
     *
     * @param  array{sector_id?: int, department_id?: int, designation_id?: int, device_id?: string}  $masterData
     */
    private function applyMasterDataConstraints(Builder $query, array $masterData): Builder
    {
        $sectorId = (int) ($masterData['sector_id'] ?? 0);
        $departmentId = (int) ($masterData['department_id'] ?? 0);
        $designationId = (int) ($masterData['designation_id'] ?? 0);
        $deviceId = trim((string) ($masterData['device_id'] ?? ''));

        return $query
            ->when($sectorId > 0, fn (Builder $query) => $query->where('sector_id', $sectorId))
            ->when($departmentId > 0, fn (Builder $query) => $query->where('department_id', $departmentId))
            ->when($designationId > 0, fn (Builder $query) => $query->where('designation_id', $designationId))
            ->when($deviceId !== '', function (Builder $query) use ($deviceId) {
                // mobile_location_pings.employee_id stores the pin (or the
                // erp_employee_id when the pin is empty), so matching either
                // column against the device's ping employee ids is correct.
                $deviceEmployeeIds = $this->employeeIdsForDevice($deviceId);
                $ids = $deviceEmployeeIds === [] ? [0] : $deviceEmployeeIds;

                return $query->where(fn (Builder $query) => $query
                    ->whereIn('pin', $ids)
                    ->orWhereIn('erp_employee_id', $ids));
            });
    }

    /**
     * @return list<int> distinct employee identifiers that have pings from the device
     */
    private function employeeIdsForDevice(string $deviceId): array
    {
        return MobileLocationPing::query()
            ->where('device_id', $deviceId)
            ->where('employee_id', '>', 0)
            ->distinct()
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @return array{id: int, name: string, pin: int, label: string, designation: string, search: string}
     */
    private function row(int $pin, string $name, string $designation = ''): array
    {
        $label = $name.' (PIN '.$pin.')';

        return [
            'id' => $pin,
            'name' => $name,
            'pin' => $pin,
            'label' => $label,
            'designation' => trim($designation),
            'search' => strtolower(implode(' ', array_filter([
                $name,
                (string) $pin,
                $designation,
            ]))),
        ];
    }
}
