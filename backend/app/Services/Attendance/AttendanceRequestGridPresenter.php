<?php

namespace App\Services\Attendance;

use App\Services\Erp\ErpApiClient;
use App\Services\Erp\ErpLocalMasterDataReader;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class AttendanceRequestGridPresenter
{
    public function __construct(
        private ErpApiClient $erp,
        private DeviceUserProfileResolver $deviceUsers,
        private ErpLocalMasterDataReader $localMaster,
    ) {}

    /**
     * @return array<int, array{employee_name: string, erp_employee_id: int|null, emp_id: string|null, sector_name: string, sector_code: int|null, designation: string, department: string, requested_time: string, date_label: string}>
     */
    public function forRows(LengthAwarePaginator $rows, ?string $erpToken): array
    {
        $meta = [];
        $employeeProfiles = [];
        $sectorNames = [];
        $sectorCodes = [];

        try {
            $employeeProfiles = $this->resolveEmployeeProfiles($rows, $erpToken);
            $sectors = $this->resolveSectorNames($rows, $erpToken);
            $sectorNames = $sectors['names'];
            $sectorCodes = $sectors['codes'];
        } catch (Throwable $exception) {
            Log::warning('Attendance request ERP enrichment failed', [
                'message' => $exception->getMessage(),
            ]);
        }

        foreach ($rows->items() as $row) {
            $in = $row->requested_in_time ? Carbon::parse($row->requested_in_time)->format('H:i') : null;
            $out = $row->requested_out_time ? Carbon::parse($row->requested_out_time)->format('H:i') : null;

            $profile = $employeeProfiles[(int) $row->employee_id] ?? null;
            $sectorId = $row->sector_id ? (int) $row->sector_id : 0;
            if ($sectorId <= 0 && isset($profile['sector_id']) && (int) $profile['sector_id'] > 0) {
                $sectorId = (int) $profile['sector_id'];
            }

            $meta[$row->id] = [
                'employee_name' => $profile['name'] ?? "Employee #{$row->employee_id}",
                'erp_employee_id' => $profile['erp_employee_id'] ?? null,
                'emp_id' => $profile['emp_id'] ?? null,
                'sector_name' => $sectorId > 0
                    ? ($sectorNames[$sectorId] ?? '—')
                    : '—',
                'sector_code' => $sectorId > 0 ? ($sectorCodes[$sectorId] ?? null) : null,
                'designation' => $profile['designation'] ?? '—',
                'department' => $profile['department'] ?? '—',
                'requested_time' => $this->formatRequestedTimeLabel($in, $out),
                'date_label' => $row->request_date
                    ? Carbon::parse($row->request_date)->format('Y-m-d')
                    : '—',
            ];
        }

        return $meta;
    }

    /**
     * Always show in/out halves: "HH:mm / HH:mm" or "HH:mm / no out time yet".
     */
    private function formatRequestedTimeLabel(?string $in, ?string $out): string
    {
        if ($in === null && $out === null) {
            return '—';
        }

        $inLabel = $in ?? '—';
        $outLabel = $out ?? 'no out time yet';

        return "{$inLabel} / {$outLabel}";
    }

    /**
     * Sector names and HRM sector codes for every sector id these rows touch.
     *
     * The local mirror supplies both name and `sector_code` from a single
     * query; the ERP sector list only overrides them when it answers, and its
     * payload carries the portable code too.
     *
     * @return array{names: array<int, string>, codes: array<int, int|null>}
     */
    private function resolveSectorNames(LengthAwarePaginator $rows, ?string $erpToken): array
    {
        $sectorIds = $rows->getCollection()->pluck('sector_id')->unique()->filter()->map(fn ($id) => (int) $id)->all();
        $localProfiles = $this->localMaster->profilesByPins(
            $rows->getCollection()->pluck('employee_id')->map(fn ($id) => (int) $id)->all()
        );
        foreach ($localProfiles as $profile) {
            if (($profile['sector_id'] ?? null) !== null && (int) $profile['sector_id'] > 0) {
                $sectorIds[] = (int) $profile['sector_id'];
            }
        }
        $sectorIds = collect($sectorIds)->unique()->filter()->values();
        if ($sectorIds->isEmpty()) {
            return ['names' => [], 'codes' => []];
        }

        $localSectors = $this->localMaster->sectorsByIds($sectorIds->all());

        $names = [];
        $codes = [];
        foreach ($localSectors as $sectorId => $sector) {
            $names[(int) $sectorId] = $sector['name'];
            if ($sector['sector_code'] !== null) {
                $codes[(int) $sectorId] = $sector['sector_code'];
            }
        }

        $token = is_string($erpToken) ? trim($erpToken) : '';

        if ($this->erp->isEnabled()) {
            foreach ($this->erp->getApprovedSectorsWithTokenCached($token !== '' ? $token : null) as $sector) {
                $names[(int) $sector['id']] = (string) $sector['name'];

                $code = $sector['sectorCode'] ?? null;
                if ($code !== null && $code !== '') {
                    $codes[(int) $sector['id']] = (int) $code;
                }
            }
        }

        foreach ($sectorIds as $sectorId) {
            if ($sectorId <= 0 || isset($names[$sectorId])) {
                continue;
            }

            if (! $this->erp->isEnabled()) {
                continue;
            }

            $fallback = $this->erp->sectorName($sectorId);
            if (! str_starts_with($fallback, 'Sector #')) {
                $names[$sectorId] = $fallback;
            }
        }

        return ['names' => $names, 'codes' => $codes];
    }

    /**
     * @return array<int, array{name: string, designation: string|null, department: string|null, erp_employee_id: int|null, emp_id: string|null}>
     */
    private function resolveEmployeeProfiles(LengthAwarePaginator $rows, ?string $erpToken): array
    {
        $lookups = [];
        $deviceSnByPin = [];
        $seen = [];

        foreach ($rows->getCollection() as $row) {
            $employeeId = (int) $row->employee_id;
            if ($employeeId <= 0) {
                continue;
            }

            if (! isset($deviceSnByPin[$employeeId]) && filled($row->device_identifier)) {
                $deviceSnByPin[$employeeId] = (string) $row->device_identifier;
            }

            if (isset($seen[$employeeId])) {
                continue;
            }

            $seen[$employeeId] = true;
            $lookups[] = [
                'id' => $employeeId,
                'sector_id' => $row->sector_id ? (int) $row->sector_id : null,
            ];
        }

        if ($lookups === []) {
            return [];
        }

        $profiles = [];
        $token = is_string($erpToken) ? trim($erpToken) : '';

        // Local durable mirrors first (offline-friendly; filled by 15-min master sync).
        $localProfiles = $this->localMaster->profilesByPins(array_column($lookups, 'id'));
        foreach ($localProfiles as $pin => $localProfile) {
            $profiles[(int) $pin] = $this->mergeProfile(null, $localProfile);
        }

        if ($this->erp->isEnabled()) {
            $profilesFromErp = $this->erp->lookupEmployeeProfilesByIds($token !== '' ? $token : null, $lookups);
            foreach ($profilesFromErp as $pin => $erpProfile) {
                $profiles[(int) $pin] = $this->mergeProfile($profiles[(int) $pin] ?? null, [
                    'name' => $erpProfile['name'] ?? '',
                    'designation' => $erpProfile['designation'] ?? null,
                    'department' => $erpProfile['department'] ?? null,
                    'erp_employee_id' => $erpProfile['erp_employee_id'] ?? ($profiles[(int) $pin]['erp_employee_id'] ?? null),
                    'emp_id' => $erpProfile['emp_id'] ?? ($profiles[(int) $pin]['emp_id'] ?? null),
                ]);
            }
        }

        // Single batched resolve-pin pass only for pins still missing a usable name.
        if ($this->erp->isEnabled()) {
            $pinsNeedingResolve = [];
            foreach ($lookups as $lookup) {
                $pin = (int) $lookup['id'];
                if ($pin <= 0) {
                    continue;
                }

                $profile = $profiles[$pin] ?? null;
                if ($profile !== null && trim((string) ($profile['name'] ?? '')) !== '') {
                    continue;
                }

                $pinsNeedingResolve[] = $pin;
            }

            if ($pinsNeedingResolve !== []) {
                $resolved = $this->erp->resolveEmployeeProfilesByZktecoPins(
                    $token !== '' ? $token : null,
                    $pinsNeedingResolve
                );

                foreach ($resolved as $pin => $erpProfile) {
                    $profiles[$pin] = $this->mergeProfile($profiles[$pin] ?? null, [
                        'name' => $erpProfile['name'],
                        'designation' => $erpProfile['designation'],
                        'department' => $erpProfile['department'],
                        'erp_employee_id' => $erpProfile['employeeId'],
                        'emp_id' => $erpProfile['emp_id'],
                    ]);
                }
            }
        }

        // Fill designation/department from local mirrors even when name already exists.
        foreach ($lookups as $lookup) {
            $pin = (int) $lookup['id'];
            $local = $localProfiles[$pin] ?? null;
            if ($local === null) {
                continue;
            }

            $profiles[$pin] = $this->mergeProfile($profiles[$pin] ?? null, [
                'name' => $local['name'] ?? '',
                'designation' => $local['designation'] ?? null,
                'department' => $local['department'] ?? null,
                'erp_employee_id' => $local['erp_employee_id'] ?? null,
                'emp_id' => $local['emp_id'] ?? null,
            ]);
        }

        $allPins = collect($lookups)->pluck('id')->all();
        $deviceProfiles = $this->deviceUsers->resolveByPins($allPins, $deviceSnByPin);

        foreach ($deviceProfiles as $pin => $deviceProfile) {
            if (isset($profiles[$pin]['name']) && trim((string) $profiles[$pin]['name']) !== '') {
                // Keep local/ERP designation & department; only use device for missing name.
                continue;
            }

            $profiles[$pin] = $this->mergeProfile($profiles[$pin] ?? null, [
                'name' => $deviceProfile['name'],
                'designation' => $profiles[$pin]['designation'] ?? null,
                'department' => $profiles[$pin]['department'] ?? null,
                'erp_employee_id' => $deviceProfile['erp_employee_id'] ?? ($profiles[$pin]['erp_employee_id'] ?? null),
            ]);
        }

        // Optional non-blocking metadata fill via ERP employee id (already batched/cached).
        // Skip when designation/department already present from local sync.
        $metadataLookups = [];
        foreach ($deviceProfiles as $pin => $deviceProfile) {
            if (($deviceProfile['erp_employee_id'] ?? null) === null) {
                continue;
            }

            $profile = $profiles[$pin] ?? null;
            if ($this->employeeProfileHasMetadata($profile)) {
                continue;
            }

            $sectorId = collect($lookups)->firstWhere('id', $pin)['sector_id'] ?? null;
            $metadataLookups[] = [
                'id' => (int) $deviceProfile['erp_employee_id'],
                'sector_id' => $sectorId,
                'pin' => $pin,
            ];
        }

        if ($metadataLookups !== [] && $this->erp->isEnabled()) {
            $erpById = $this->erp->lookupEmployeeProfilesByIds($token !== '' ? $token : null, array_map(
                fn (array $lookup) => ['id' => $lookup['id'], 'sector_id' => $lookup['sector_id']],
                $metadataLookups
            ));

            foreach ($metadataLookups as $lookup) {
                $pin = (int) $lookup['pin'];
                $erpProfile = $erpById[(int) $lookup['id']] ?? null;
                if ($erpProfile === null) {
                    continue;
                }

                $profiles[$pin] = $this->mergeProfile($profiles[$pin] ?? null, [
                    'name' => $erpProfile['name'],
                    'designation' => $erpProfile['designation'],
                    'department' => $erpProfile['department'],
                    'erp_employee_id' => (int) $lookup['id'],
                ]);
            }
        }

        // Name-based enrichment for rows missing metadata (sector list is Redis-cached).
        $nameHints = [];
        foreach ($lookups as $lookup) {
            $pin = (int) $lookup['id'];
            $profile = $profiles[$pin] ?? null;
            $name = trim((string) ($profile['name'] ?? ''));
            if ($this->employeeProfileHasMetadata($profile)) {
                continue;
            }

            if ($name === '') {
                continue;
            }

            $nameHints[] = [
                'pin' => $pin,
                'sector_id' => $lookup['sector_id'] ?? null,
                'name' => $name,
            ];
        }

        if ($nameHints !== [] && $this->erp->isEnabled()) {
            $this->erp->enrichEmployeeProfilesByNames($token !== '' ? $token : null, $nameHints, $profiles);
        }

        return $profiles;
    }

    /**
     * @param  array{name?: string, designation?: string|null, department?: string|null, erp_employee_id?: int|null, emp_id?: string|null, sector_id?: int|null}|null  $existing
     * @param  array{name?: string, designation?: string|null, department?: string|null, erp_employee_id?: int|null, emp_id?: string|null, sector_id?: int|null}  $incoming
     * @return array{name: string, designation: string|null, department: string|null, erp_employee_id: int|null, emp_id: string|null, sector_id: int|null}
     */
    private function mergeProfile(?array $existing, array $incoming): array
    {
        $existing = is_array($existing) ? $existing : [];

        return [
            'name' => trim((string) ($incoming['name'] ?? $existing['name'] ?? '')),
            'designation' => $incoming['designation'] ?? $existing['designation'] ?? null,
            'department' => $incoming['department'] ?? $existing['department'] ?? null,
            'erp_employee_id' => $incoming['erp_employee_id'] ?? $existing['erp_employee_id'] ?? null,
            'emp_id' => $incoming['emp_id'] ?? $existing['emp_id'] ?? null,
            'sector_id' => $incoming['sector_id'] ?? $existing['sector_id'] ?? null,
        ];
    }

    /**
     * @param  array{name?: string, designation?: string|null, department?: string|null}|null  $profile
     */
    private function employeeProfileHasMetadata(?array $profile): bool
    {
        if ($profile === null) {
            return false;
        }

        return ($profile['designation'] ?? null) !== null
            && ($profile['department'] ?? null) !== null;
    }
}
