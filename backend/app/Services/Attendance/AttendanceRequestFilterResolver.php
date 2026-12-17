<?php

namespace App\Services\Attendance;

use App\Services\Erp\ErpApiClient;
use Illuminate\Database\Eloquent\Builder;

class AttendanceRequestFilterResolver
{
    public function __construct(private ErpApiClient $erp) {}

    /**
     * @param  array{
     *   employee_id?: int|null,
     *   sector_id?: int|null,
     *   designation?: string|null,
     *   department?: string|null,
     *   date_from?: string|null,
     *   date_to?: string|null,
     *   status?: string|null
     * }  $filters
     * @return array{query: Builder, warnings: array<int, string>}
     */
    public function apply(Builder $query, array $filters, ?string $erpToken): array
    {
        $warnings = [];

        $employeeId = isset($filters['employee_id']) ? (int) $filters['employee_id'] : 0;
        if ($employeeId > 0) {
            $query->where('employee_id', $employeeId);
        }

        $sectorId = isset($filters['sector_id']) ? (int) $filters['sector_id'] : 0;
        if ($sectorId > 0) {
            $query->where('sector_id', $sectorId);
        }

        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dateFrom !== '') {
            $query->whereDate('request_date', '>=', $dateFrom);
        }

        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateTo !== '') {
            $query->whereDate('request_date', '<=', $dateTo);
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->where('status', $status);
        }

        $designation = trim((string) ($filters['designation'] ?? ''));
        $department = trim((string) ($filters['department'] ?? ''));

        if ($designation !== '' || $department !== '') {
            $token = is_string($erpToken) ? trim($erpToken) : '';

            if (! $this->erp->isEnabled()) {
                $warnings[] = 'Designation and department filters require ERP to be enabled.';
            } else {
                $employeeIds = $this->resolveEmployeeIdsForMetadata(
                    $token !== '' ? $token : null,
                    $sectorId > 0 ? $sectorId : null,
                    $designation,
                    $department
                );

                if ($employeeIds === []) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereIn('employee_id', $employeeIds);
                }
            }
        }

        return ['query' => $query, 'warnings' => $warnings];
    }

    /**
     * @return array<int, int>
     */
    private function resolveEmployeeIdsForMetadata(
        ?string $token,
        ?int $sectorId,
        string $designation,
        string $department
    ): array {
        $ids = null;

        if ($designation !== '') {
            $ids = $this->employeeIdsMatchingField($token, $sectorId, $designation, 'designation');
        }

        if ($department !== '') {
            $departmentIds = $this->employeeIdsMatchingField($token, $sectorId, $department, 'department');
            $ids = $ids === null ? $departmentIds : array_values(array_intersect($ids, $departmentIds));
        }

        return $ids ?? [];
    }

    /**
     * @return array<int, int>
     */
    private function employeeIdsMatchingField(?string $token, ?int $sectorId, string $term, string $field): array
    {
        $employees = $this->erp->searchEmployeesWithToken($token, $term, $sectorId, 200);
        $needle = strtolower($term);

        return $employees
            ->filter(function (array $row) use ($field, $needle) {
                $value = strtolower((string) ($row[$field] ?? ''));

                return $value !== '' && str_contains($value, $needle);
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }
}
