<?php

namespace App\Services\Erp;

use App\Models\ErpDepartment;
use App\Models\ErpDesignation;
use App\Models\ErpEmployee;
use App\Models\ErpSector;
use App\Support\SafeCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class ErpMasterDataSyncService
{
    /** Previous successful approved-directory size, used by the prune guard. */
    private const DIRECTORY_BASELINE_KEY = 'erp.directory.last_count';

    public function __construct(private ErpApiClient $erp) {}

    /**
     * @return array{directory: int, sectors: int, departments: int, designations: int, employees: int, warmed: int, terminated: int, error: string|null}
     */
    public function sync(?string $token = null, bool $pretend = false): array
    {
        $stats = [
            'directory' => 0,
            'sectors' => 0,
            'departments' => 0,
            'designations' => 0,
            'employees' => 0,
            'warmed' => 0,
            'terminated' => 0,
            'error' => null,
        ];

        if (! $this->erp->isEnabled()) {
            return $stats;
        }

        $token = is_string($token) ? trim($token) : '';
        $syncedAt = Carbon::now();

        try {
            $sectors = $this->erp->getApprovedSectorsWithToken($token !== '' ? $token : null);
            $stats['sectors'] = $sectors->count();

            if (! $pretend) {
                foreach ($sectors as $sector) {
                    ErpSector::query()->updateOrCreate(
                        ['id' => (int) $sector['id']],
                        [
                            'sector_code' => $this->resolveSectorCode($sector),
                            'name' => (string) $sector['name'],
                            'is_farm' => (bool) ($sector['isFarm'] ?? $sector['is_farm'] ?? false),
                            'synced_at' => $syncedAt,
                        ]
                    );
                }
            }

            $directory = $this->erp->fetchApprovedEmployeeDirectory($token !== '' ? $token : null);
            $stats['directory'] = $directory->count();
            $stats['employees'] = $directory->count();
            $stats['error'] = $this->erp->lastDirectoryError();

            // Employees whose sector came from the facility row itself; the
            // per-sector enrichment must not overwrite those.
            $facilitySectors = $directory
                ->filter(fn (array $row): bool => (int) ($row['sector_id'] ?? 0) > 0)
                ->mapWithKeys(fn (array $row): array => [(int) $row['erp_employee_id'] => true])
                ->all();

            if ($pretend) {
                // Preview what a real run would terminate, without touching a row.
                $stats['terminated'] = $this->countWouldTerminate($directory);
            } else {
                // Captured before the upsert flips them back to approved, so a
                // re-hired employee gets an accurate transition timestamp.
                $previouslyTerminated = ErpEmployee::query()
                    ->where('employment_status', ErpEmployee::STATUS_TERMINATED)
                    ->pluck('erp_employee_id')
                    ->all();

                foreach ($directory as $row) {
                    $attributes = [
                        'emp_id' => $row['emp_id'],
                        'pin' => (int) $row['pin'] > 0 ? (int) $row['pin'] : (int) $row['erp_employee_id'],
                        'name' => $row['name'],
                        'employment_status' => ErpEmployee::STATUS_APPROVED,
                        'synced_at' => $syncedAt,
                    ];

                    // The facility row is the authoritative posting, so its
                    // sector wins over whatever the enrichment loop guesses.
                    if ((int) ($row['sector_id'] ?? 0) > 0) {
                        $attributes['sector_id'] = (int) $row['sector_id'];
                    }

                    ErpEmployee::query()->updateOrCreate(
                        ['erp_employee_id' => (int) $row['erp_employee_id']],
                        $attributes
                    );
                }

                $rehired = array_values(array_intersect(
                    array_map('intval', $previouslyTerminated),
                    $directory->pluck('erp_employee_id')->map(fn ($id): int => (int) $id)->all()
                ));

                if ($rehired !== []) {
                    ErpEmployee::query()
                        ->whereIn('erp_employee_id', $rehired)
                        ->update(['status_changed_at' => $syncedAt]);
                }

                $stats['terminated'] = $this->sweepMissingEmployees($directory->count(), $syncedAt);
            }

            $employeesByEmpId = [];
            $employeesByPin = [];
            if (! $pretend) {
                foreach (ErpEmployee::query()->get(['erp_employee_id', 'emp_id', 'pin']) as $employee) {
                    if (filled($employee->emp_id)) {
                        $employeesByEmpId[strtolower((string) $employee->emp_id)] = (int) $employee->erp_employee_id;
                    }
                    if ($employee->pin) {
                        $employeesByPin[(int) $employee->pin] = (int) $employee->erp_employee_id;
                    }
                }
            } else {
                foreach ($directory as $row) {
                    if (filled($row['emp_id'])) {
                        $employeesByEmpId[strtolower((string) $row['emp_id'])] = (int) $row['erp_employee_id'];
                    }
                    if ((int) $row['pin'] > 0) {
                        $employeesByPin[(int) $row['pin']] = (int) $row['erp_employee_id'];
                    }
                }
            }

            $departmentCache = [];
            $designationCache = [];
            $warmBucket = [];

            foreach ($sectors as $sector) {
                $sectorId = (int) $sector['id'];
                if ($sectorId <= 0) {
                    continue;
                }

                $sectorEmployees = $this->erp->fetchSectorEmployeeSearchInfo(
                    $token !== '' ? $token : null,
                    $sectorId
                );

                foreach ($sectorEmployees as $row) {
                    $empCode = strtolower(trim((string) ($row['emp_code'] ?? '')));
                    $pin = (int) ($row['id'] ?? 0);
                    $erpEmployeeId = $employeesByEmpId[$empCode] ?? ($employeesByPin[$pin] ?? null);

                    $departmentName = $this->nullableString($row['department'] ?? null);
                    $designationName = $this->nullableString($row['designation'] ?? null);

                    if ($pretend) {
                        if ($departmentName !== null) {
                            $stats['departments']++;
                        }
                        if ($designationName !== null) {
                            $stats['designations']++;
                        }

                        continue;
                    }

                    $departmentId = null;
                    if ($departmentName !== null) {
                        $departmentId = $this->ensureDepartment($departmentName, $syncedAt, $departmentCache);
                    }

                    $designationId = null;
                    if ($designationName !== null) {
                        $designationId = $this->ensureDesignation($designationName, $departmentId, $syncedAt, $designationCache);
                    }

                    if ($erpEmployeeId === null) {
                        continue;
                    }

                    $updates = [
                        'synced_at' => $syncedAt,
                    ];

                    // The facility directory already carries the employee's
                    // real sector; the search-info sector is only a fallback.
                    if (! isset($facilitySectors[$erpEmployeeId])) {
                        $updates['sector_id'] = $sectorId;
                    }

                    $name = trim((string) ($row['name'] ?? ''));
                    if ($name !== '' && $name !== 'Unknown') {
                        $updates['name'] = $name;
                    }

                    if ($departmentName !== null) {
                        $updates['department_name'] = $departmentName;
                        $updates['department_id'] = $departmentId;
                    }

                    if ($designationName !== null) {
                        $updates['designation_name'] = $designationName;
                        $updates['designation_id'] = $designationId;
                    }

                    // Keep pin = ERP employee id (device PIN). Do not overwrite from emp_id suffix.

                    if ($empCode !== '') {
                        $updates['emp_id'] = (string) ($row['emp_code'] ?? null);
                    }

                    ErpEmployee::query()->where('erp_employee_id', $erpEmployeeId)->update($updates);

                    $warmPin = $erpEmployeeId;
                    $warmBucket[$warmPin] = [
                        'employeeId' => $erpEmployeeId,
                        'emp_id' => $row['emp_code'] ?? null,
                        'name' => $name !== '' ? $name : (string) (ErpEmployee::query()->find($erpEmployeeId)?->name ?? ''),
                        'designation' => $designationName,
                        'department' => $departmentName,
                        'sectorId' => $sectorId,
                    ];
                }
            }

            if (! $pretend) {
                $stats['departments'] = ErpDepartment::query()->count();
                $stats['designations'] = ErpDesignation::query()->count();
                $stats['employees'] = ErpEmployee::query()->count();
                $stats['warmed'] = $this->erp->warmEmployeeProfilesFromZktecoPinResults($warmBucket);
            }
        } catch (Throwable $exception) {
            Log::warning('ERP master data sync failed', [
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        return $stats;
    }

    /**
     * Employees the approved directory no longer lists are terminated locally.
     *
     * The guard compares the fetched directory with the **previous directory
     * size**, not with the local row count: the local mirror is expected to be
     * larger than the directory (that backlog is what this sweep clears), so
     * using it as the baseline would skip the very first correction — exactly
     * what happened on the 956-row mirror against a 738-employee directory.
     * A truncated ERP response still cannot wipe the roster.
     */
    private function sweepMissingEmployees(int $directoryCount, Carbon $syncedAt): int
    {
        if ($this->guardBlocksSweep($directoryCount)) {
            return 0;
        }

        $stale = ErpEmployee::query()
            ->where('employment_status', ErpEmployee::STATUS_APPROVED)
            ->where(function ($query) use ($syncedAt): void {
                $query->whereNull('synced_at')->orWhere('synced_at', '<', $syncedAt);
            });

        $count = $stale->update([
            'employment_status' => ErpEmployee::STATUS_TERMINATED,
            'status_changed_at' => now(),
        ]);

        // Only a complete read updates the baseline; a skipped run keeps the
        // previous size so the next partial response is still caught.
        SafeCache::put(self::DIRECTORY_BASELINE_KEY, $directoryCount, now()->addDays(90));

        if ($count > 0) {
            Log::info('ERP employee sweep terminated employees missing from the approved directory', [
                'count' => $count,
                'directory' => $directoryCount,
            ]);
        }

        return $count;
    }

    /**
     * Preview for `--pretend`: how many active rows the next real run would
     * terminate, behind the same guard, without writing anything.
     *
     * @param  Collection<int, array<string, mixed>>  $directory
     */
    private function countWouldTerminate(Collection $directory): int
    {
        if ($this->guardBlocksSweep($directory->count())) {
            return 0;
        }

        $ids = $directory->pluck('erp_employee_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return ErpEmployee::query()
            ->active()
            ->whereNotIn('erp_employee_id', $ids)
            ->count();
    }

    /**
     * True when the sweep must be skipped: disabled by config, an empty
     * directory, or a directory that shrank below the ratio of the previous
     * successful read.
     */
    private function guardBlocksSweep(int $directoryCount): bool
    {
        if (! (bool) config('erp.prune_missing_from_directory', true) || $directoryCount <= 0) {
            return true;
        }

        $ratio = max(0.0, min(1.0, (float) config('erp.prune_missing_min_ratio', 0.8)));
        $baseline = (int) SafeCache::get(self::DIRECTORY_BASELINE_KEY, 0);

        if ($baseline > 0 && $directoryCount < (int) ceil($baseline * $ratio)) {
            Log::warning('ERP employee sweep skipped: directory shrank unexpectedly', [
                'directory' => $directoryCount,
                'previous_directory' => $baseline,
                'min_ratio' => $ratio,
            ]);

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, int>  $cache
     */
    private function ensureDepartment(string $name, Carbon $syncedAt, array &$cache): int
    {
        $key = strtolower($name);
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        $row = ErpDepartment::query()->updateOrCreate(
            ['name' => $name],
            ['synced_at' => $syncedAt]
        );
        $cache[$key] = (int) $row->id;

        return $cache[$key];
    }

    /**
     * @param  array<string, int>  $cache
     */
    private function ensureDesignation(string $name, ?int $departmentId, Carbon $syncedAt, array &$cache): int
    {
        $key = strtolower($name).'|'.($departmentId ?? '0');
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        $row = ErpDesignation::query()->updateOrCreate(
            ['name' => $name],
            [
                'department_id' => $departmentId,
                'synced_at' => $syncedAt,
            ]
        );
        $cache[$key] = (int) $row->id;

        return $cache[$key];
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * The integer sector code HRM now sends beside the sector id.
     *
     * `sectorCode` is the portable number the other apps store, so it wins over
     * this app's own `code` key; the row's `id` is the fallback for an ERP build
     * that has not shipped the field yet. A code that is missing, non-numeric or
     * zero becomes null rather than 0, so `sector_code` stays nullable and the
     * unique index keeps meaning "one code, one sector".
     *
     * @param  array<string, mixed>  $sector
     */
    private function resolveSectorCode(array $sector): ?int
    {
        $code = $sector['sectorCode'] ?? $sector['sector_code'] ?? $sector['code'] ?? $sector['id'] ?? null;

        if (! is_numeric($code)) {
            return null;
        }

        $code = (int) $code;

        return $code > 0 ? $code : null;
    }
}
