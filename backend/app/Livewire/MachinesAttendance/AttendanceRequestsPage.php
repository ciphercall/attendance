<?php

namespace App\Livewire\MachinesAttendance;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Services\Attendance\AttendanceRequestFilterResolver;
use App\Services\Attendance\AttendanceRequestGridPresenter;
use App\Services\AttendanceDeviceRegistryService;
use App\Services\Erp\ErpApiClient;
use App\Services\Erp\ErpRequestTokenResolver;
use App\Support\SafeCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithPagination;

class AttendanceRequestsPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public string $filter_employee_id_input = '';

    public int $filter_employee_id = 0;

    public string $filter_employee_search = '';

    public string $filter_employee_label = '';

    public int $filter_sector_id = 0;

    public string $filter_sector_search = '';

    public string $filter_designation = '';

    public string $filter_department = '';

    public string $filter_date_from = '';

    public string $filter_date_to = '';

    public string $filter_status = '';

    /** @var array<string, mixed> */
    public array $appliedFilters = [];

    public string $supervisorRemarks = '';

    public string $hrRemarks = '';

    /** Request shown in the detail drawer (null = closed). */
    public ?int $detailId = null;

    public string $filterSectorStatus = 'ok';

    public string $filterEmployeeStatus = 'ok';

    public string $filterMetadataStatus = 'ok';

    /** @var array<int, array{id: int, name: string, emp_code?: string|null, designation?: string|null, department?: string|null}> */
    public array $filterEmployeeOptions = [];

    /** @var array<int, string> */
    public array $filterDesignationOptions = [];

    /** @var array<int, string> */
    public array $filterDepartmentOptions = [];

    public ?string $filterEmployeeOptionsKey = null;

    public function applyFilters(): void
    {
        $this->appliedFilters = $this->buildFilterSnapshot();
        $this->resetPage();

        $designation = trim($this->filter_designation);
        $department = trim($this->filter_department);
        if ($designation !== '' || $department !== '') {
            $erpApi = app(ErpApiClient::class);
            $token = app(ErpRequestTokenResolver::class)->resolve(request());
            if (! $erpApi->isEnabled()) {
                session()->flash('warning', 'Designation and department filters require ERP to be enabled.');
            }
        }
    }

    public function clearFilters(): void
    {
        $this->reset(
            'filter_employee_id_input',
            'filter_employee_id',
            'filter_employee_search',
            'filter_employee_label',
            'filter_sector_id',
            'filter_sector_search',
            'filter_designation',
            'filter_department',
            'filter_date_from',
            'filter_date_to',
            'filter_status',
            'appliedFilters',
        );
        $this->appliedFilters = [];
        $this->filterSectorStatus = 'ok';
        $this->filterEmployeeStatus = 'ok';
        $this->filterMetadataStatus = 'ok';
        $this->forgetCachedFilterSectors();
        $this->resetFilterEmployeeOptionsCache();
        $this->resetPage();
    }

    public function selectFilterDesignation(string $value): void
    {
        $this->filter_designation = $value;
    }

    public function clearFilterDesignation(): void
    {
        $this->filter_designation = '';
        $this->filterMetadataStatus = 'ok';
    }

    public function selectFilterDepartment(string $value): void
    {
        $this->filter_department = $value;
    }

    public function clearFilterDepartment(): void
    {
        $this->filter_department = '';
        $this->filterMetadataStatus = 'ok';
    }

    public function selectFilterSector(int $id, string $label): void
    {
        $this->filter_sector_id = $id;
        $this->filter_sector_search = $label;
        $this->resetFilterEmployeeOptionsCache();
        $this->clearFilterEmployee();
    }

    public function clearFilterSector(): void
    {
        $this->filter_sector_id = 0;
        $this->filter_sector_search = '';
        $this->resetFilterEmployeeOptionsCache();
        $this->clearFilterEmployee();
    }

    public function selectFilterEmployee(int $id, string $label, ?string $designation = null, ?string $department = null): void
    {
        $this->filter_employee_id = $id;
        $this->filter_employee_label = $label;
        $this->filter_employee_search = $label;
        $this->filter_employee_id_input = (string) $id;

        $designation = $designation !== null ? trim($designation) : '';
        $department = $department !== null ? trim($department) : '';

        if ($designation === '' || $department === '') {
            $erpApi = app(ErpApiClient::class);
            $erpToken = app(ErpRequestTokenResolver::class)->resolve(request());

            if ($erpApi->isEnabled()) {
                $sectorId = $this->filter_sector_id > 0 ? $this->filter_sector_id : null;
                $resolvedToken = is_string($erpToken) && trim($erpToken) !== '' ? trim($erpToken) : null;

                foreach ($this->filterEmployeeOptions as $option) {
                    if ((int) ($option['id'] ?? 0) !== $id) {
                        continue;
                    }

                    if ($designation === '' && ! empty($option['designation'])) {
                        $designation = trim((string) $option['designation']);
                    }

                    if ($department === '' && ! empty($option['department'])) {
                        $department = trim((string) $option['department']);
                    }

                    break;
                }

                if ($designation === '' || $department === '') {
                    $employee = $erpApi->findEmployeeWithToken($resolvedToken, $id, $sectorId);

                    if ((! $employee || $designation === '' || $department === '') && $sectorId !== null) {
                        $employee = $erpApi->findEmployeeWithToken($resolvedToken, $id, null) ?? $employee;
                    }

                    if ($employee) {
                        if ($designation === '' && ! empty($employee['designation'])) {
                            $designation = trim((string) $employee['designation']);
                        }

                        if ($department === '' && ! empty($employee['department'])) {
                            $department = trim((string) $employee['department']);
                        }
                    }
                }
            }
        }

        if ($designation !== '') {
            $this->filter_designation = $designation;
        }

        if ($department !== '') {
            $this->filter_department = $department;
        }
    }

    public function clearFilterEmployee(): void
    {
        $this->filter_employee_id = 0;
        $this->filter_employee_search = '';
        $this->filter_employee_label = '';
        $this->filter_employee_id_input = '';
        $this->filterEmployeeStatus = 'ok';
    }

    public function updatedFilterSectorId(): void
    {
        $this->resetFilterEmployeeOptionsCache();
        $this->clearFilterEmployee();
    }

    public function ensureFilterEmployeeOptions(): void
    {
        $erpApi = app(ErpApiClient::class);
        $erpToken = app(ErpRequestTokenResolver::class)->resolve(request());
        $key = $this->filter_sector_id > 0 ? 'sector:'.$this->filter_sector_id : 'all';

        if ($this->filterEmployeeOptionsKey === $key && $this->filterEmployeeOptions !== []) {
            return;
        }

        $this->filterEmployeeStatus = 'ok';

        if (! $erpApi->isEnabled()) {
            $this->filterEmployeeStatus = 'disabled';
            $this->resetFilterEmployeeOptionsCache();

            return;
        }

        $sectorId = $this->filter_sector_id > 0 ? $this->filter_sector_id : null;
        $employees = $erpApi->employeesForFilter(
            is_string($erpToken) && trim($erpToken) !== '' ? trim($erpToken) : null,
            $sectorId
        );

        if ($employees->isEmpty()) {
            if ($sectorId === null && $erpApi->lastEmployeeSearchSource() === null) {
                $this->filterEmployeeStatus = 'fetch_failed';
            } else {
                $this->filterEmployeeStatus = 'no_results';
            }
        }

        $this->filterEmployeeOptions = $employees->values()->all();
        $this->filterDesignationOptions = $erpApi->distinctMetadataFromEmployees($employees, 'designation')->all();
        $this->filterDepartmentOptions = $erpApi->distinctMetadataFromEmployees($employees, 'department')->all();
        $this->filterEmployeeOptionsKey = $key;
    }

    public function ensureFilterMetadataOptions(): void
    {
        $this->ensureFilterEmployeeOptions();
    }

    public function decideSupervisor(int $id, string $decision): void
    {
        $this->authorizePermission('attendance.requests.supervisor_decide');

        if ($id < 0) {
            // HRM-merged row: not a local request, so no decision is possible.
            return;
        }

        $row = $this->accessControl()->applyAttendanceRequestScope(
            AttendanceRequest::query()->whereKey($id)
        )->firstOrFail();

        $row->update([
            'supervisor_status' => $decision,
            'supervisor_remarks' => $this->supervisorRemarks,
            'workflow_stage' => $decision === 'approved' ? 'Supervisor Approved' : 'Rejected',
            'status' => $decision === 'approved' ? 'supervisor_approved' : 'rejected',
        ]);

        $this->reset('supervisorRemarks');

        $this->dispatch(
            'toast',
            type: 'success',
            message: $decision === 'approved'
                ? 'Supervisor approved the attendance request.'
                : 'Supervisor rejected the attendance request.',
        );
    }

    public function decideHr(int $id, string $decision): void
    {
        $this->authorizePermission('attendance.requests.hr_decide');

        if ($id < 0) {
            // HRM-merged row: not a local request, so no decision is possible.
            return;
        }

        $registry = app(AttendanceDeviceRegistryService::class);
        $row = $this->accessControl()->applyAttendanceRequestScope(
            AttendanceRequest::query()->whereKey($id)
        )->firstOrFail();

        if ($decision === 'approved') {
            $approval = $registry->deviceApprovalStateForAttendanceRequest($row);
            if (! $approval['eligible']) {
                session()->flash('error', $approval['message']);

                return;
            }
        }

        $row->update([
            'hr_status' => $decision,
            'hr_remarks' => $this->hrRemarks,
            'workflow_stage' => $decision === 'approved' ? 'HR Approved' : 'Rejected',
            'status' => $decision === 'approved' ? 'approved' : 'rejected',
        ]);

        $this->reset('hrRemarks');

        $this->dispatch(
            'toast',
            type: 'success',
            message: $decision === 'approved'
                ? 'HR approved the attendance request.'
                : 'HR rejected the attendance request.',
        );
    }

    /**
     * Open the read-only detail drawer for one request.
     *
     * Uses the same ACL scope as the workflow actions so a sector-managed user
     * cannot open a request outside their scope; approve/reject inside the
     * drawer stays behind the existing decide permissions.
     */
    public function openDetail(int $id): void
    {
        // Negative ids belong to rows merged in from HRM; they have no local
        // record, so there is nothing to open and no write to make.
        if ($id < 0) {
            return;
        }

        $row = $this->accessControl()
            ->applyAttendanceRequestScope(AttendanceRequest::query())
            ->findOrFail($id);

        $this->detailId = (int) $row->id;
    }

    public function closeDrawer(): void
    {
        $this->detailId = null;
    }

    public function render()
    {
        $erpApi = app(ErpApiClient::class);
        $erpToken = app(ErpRequestTokenResolver::class)->resolve(request());
        $sectors = $this->loadFilterSectors($erpApi, $erpToken);

        $query = $this->buildFilteredQuery($erpToken);
        $registry = app(AttendanceDeviceRegistryService::class);
        $totals = $this->buildStatusTotals($query);
        $rows = $query->paginate(20);
        $rowMeta = app(AttendanceRequestGridPresenter::class)->forRows($rows, $erpToken);
        $approvalMeta = $registry->deviceApprovalStatesForRows($rows->items());

        // Mobile punches are written to HRM, never to this database, so a grid
        // that reads only local rows can never show an app check-in. They are
        // appended read-only (nothing here writes), and only on the first page so
        // they are not repeated on every page of the paginator.
        $mergedCount = 0;
        if ($rows->currentPage() === 1) {
            $merged = $this->mergedHrmPunches($erpApi, $erpToken, $rows->items());

            if ($merged !== []) {
                $mergedCount = count($merged);

                foreach ($merged as $key => $entry) {
                    $rowMeta[$key] = $entry['meta'];
                    $approvalMeta[$key] = [
                        'eligible' => false,
                        'message' => 'Recorded in HRM from the mobile app — review it there.',
                    ];
                }

                $rows->setCollection(
                    $rows->getCollection()->concat(
                        collect($merged)->pluck('row')->values()->all()
                    )
                );
            }
        }

        $detail = null;
        $detailMeta = [];
        $detailApproval = ['eligible' => true, 'message' => ''];

        if ($this->detailId !== null) {
            $detail = $this->accessControl()
                ->applyAttendanceRequestScope(AttendanceRequest::query())
                ->find($this->detailId);

            if ($detail === null) {
                // The row disappeared between open and refresh (poll/delete).
                $this->detailId = null;
            } else {
                $detailMeta = app(AttendanceRequestGridPresenter::class)
                    ->forRows(new LengthAwarePaginator([$detail], 1, 1), $erpToken)[(int) $detail->id] ?? [];
                $detailApproval = $registry->deviceApprovalStateForAttendanceRequest($detail);
            }
        }

        return view('livewire.machines-attendance.attendance-requests-page', [
            'rows' => $rows,
            'rowMeta' => $rowMeta,
            'approvalMeta' => $approvalMeta,
            'sectors' => $sectors,
            'totals' => $totals,
            'detail' => $detail,
            'detailMeta' => $detailMeta,
            'detailApproval' => $detailApproval,
            'erpEnabled' => $erpApi->isEnabled(),
            'canSupervisorDecide' => $this->canPermission('attendance.requests.supervisor_decide'),
            'canHrDecide' => $this->canPermission('attendance.requests.hr_decide'),
        ])->layout('layouts.app');
    }

    /**
     * Status totals for the KPI strip. Runs on a clone of the same filtered and
     * ACL-scoped grid query, so the counters always match the rows below and the
     * filter semantics are untouched.
     *
     * @return array{pending_supervisor: int, pending_hr: int, approved: int, rejected: int, total: int}
     */
    protected function buildStatusTotals(Builder $query): array
    {
        $counts = (clone $query)
            ->reorder()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'pending_supervisor' => (int) ($counts['pending'] ?? 0),
            'pending_hr' => (int) ($counts['supervisor_approved'] ?? 0),
            'approved' => (int) ($counts['approved'] ?? 0),
            'rejected' => (int) ($counts['rejected'] ?? 0),
            'total' => (int) collect($counts)->sum(),
        ];
    }


    /**
     * Punches only HRM knows about, shaped as read-only rows for the grid.
     *
     * Read-only by construction: a synthetic row carries a null id and the
     * approval metadata marks it ineligible, so Review/approve never resolve it.
     * Nothing in this method writes to either database.
     *
     * @param  array<int, AttendanceRequest>  $localRows
     * @return array<int, array{row: AttendanceRequest, meta: array<string, mixed>}>
     */
    protected function mergedHrmPunches(ErpApiClient $erpApi, ?string $erpToken, array $localRows): array
    {
        if (! $erpApi->isEnabled()) {
            return [];
        }

        $from = trim($this->appliedFilters['date_from'] ?? '');
        $to = trim($this->appliedFilters['date_to'] ?? '');

        if ($from === '' || $to === '') {
            // An unbounded punch read would be a full-history ERP call; skip it
            // rather than pull everything on an unfiltered page.
            return [];
        }

        $sectorId = (int) ($this->appliedFilters['sector_id'] ?? 0);
        $employeeId = (int) ($this->appliedFilters['employee_id'] ?? 0);

        // Mirror applyAttendanceRequestScope() for the merged rows: a non-privileged
        // user may only see their managed sectors plus the employees they
        // supervise. Without this the merge would leak punches the local grid hides.
        $allowedSectors = null;
        $allowedEmployees = null;
        $user = Auth::user();

        if ($user && ! $this->accessControl()->isPrivileged($user)) {
            $allowedSectors = $this->accessControl()->managedSectorIds($user);
            $allowedEmployees = \App\Models\AttendanceSupervisorAssignment::query()
                ->whereIn('sector_id', $allowedSectors)
                ->where('is_active', true)
                ->pluck('subordinate_employee_id')
                ->unique()
                ->all();

            if ($allowedSectors === [] && $allowedEmployees === []) {
                return [];
            }
        }

        $employeeQuery = ErpEmployee::query();
        if ($sectorId > 0) {
            $employeeQuery->where('sector_id', $sectorId);
        }

        if ($allowedSectors !== null) {
            $employeeQuery->where(function ($scoped) use ($allowedSectors, $allowedEmployees) {
                if ($allowedSectors !== []) {
                    $scoped->whereIn('sector_id', $allowedSectors);
                }
                if (! empty($allowedEmployees)) {
                    $scoped->orWhereIn('erp_employee_id', $allowedEmployees);
                }
            });
        }

        // An explicitly selected employee is read straight from HRM. The mirror
        // lookup below must not gate it: an employee missing from (or differently
        // sectored in) this app's erp_employees copy would otherwise produce an
        // empty id set, skip the ERP call entirely, and hide a punch HRM holds.
        if ($employeeId > 0) {
            // The shortcut must not widen visibility, so a non-privileged user
            // still has to prove the employee is in scope. This fails closed: an
            // employee absent from the mirror has no sector to check against.
            if ($allowedSectors !== null) {
                $inSector = ErpEmployee::query()
                    ->where('erp_employee_id', $employeeId)
                    ->whereIn('sector_id', $allowedSectors ?: [0])
                    ->exists();
                $isSupervised = in_array($employeeId, array_map('intval', $allowedEmployees ?? []), true);

                if (! $inSector && ! $isSupervised) {
                    return [];
                }
            }

            $employeeIds = [$employeeId];
        } else {
            $employeeIds = $employeeQuery->limit(500)->pluck('erp_employee_id')->map(fn ($id) => (int) $id)->all();
        }

        if ($employeeIds === []) {
            return [];
        }

        try {
            $punches = $erpApi->fetchMobileAttendanceRequests(
                is_string($erpToken) && trim($erpToken) !== '' ? trim($erpToken) : null,
                $employeeIds,
                $from,
                $to,
                $sectorId > 0 ? $sectorId : null
            );
        } catch (\Throwable) {
            return [];
        }

        // A day this database already tracks keeps its local row.
        $localKeys = [];
        foreach ($localRows as $row) {
            $localKeys[(int) $row->employee_id.'|'.Carbon::parse($row->request_date)->format('Y-m-d')] = true;
        }

        $statusFilter = trim((string) ($this->appliedFilters['status'] ?? ''));
        $out = [];
        $virtualId = -1;

        foreach ($punches as $empId => $days) {
            $employee = ErpEmployee::query()->find((int) $empId);

            foreach ($days as $day => $punch) {
                if (isset($localKeys[(int) $empId.'|'.$day])) {
                    continue;
                }

                $status = (string) ($punch['status'] ?? 'pending');
                if ($statusFilter !== '' && strtolower($status) !== strtolower($statusFilter)) {
                    continue;
                }

                $inTime = $punch['inTime'] ?? null;
                $outTime = $punch['outTime'] ?? null;

                if ($inTime === null && $outTime === null) {
                    continue;
                }

                $row = new AttendanceRequest([
                    'employee_id' => (int) $empId,
                    'sector_id' => $employee?->sector_id,
                    'device_type' => $punch['deviceType'] ?? 'android',
                    'device_identifier' => $punch['deviceIdentifier'] ?? null,
                    'request_type' => $punch['requestType'] ?? 'self_punch',
                    'request_date' => $day,
                    'requested_in_time' => $inTime,
                    'requested_out_time' => $outTime,
                    'status' => $status,
                    'lat' => $punch['lat'] ?? null,
                    'lng' => $punch['lng'] ?? null,
                    'address' => $punch['address'] ?? null,
                ]);
                // A negative id keeps it out of every whereKey()/find() path while
                // still giving the blade a unique wire:key.
                $row->id = $virtualId--;

                $out[$row->id] = [
                    'row' => $row,
                    'meta' => [
                        'employee_name' => $employee?->name ?? "Employee #{$empId}",
                        'erp_employee_id' => (int) $empId,
                        'emp_id' => $employee?->emp_id,
                        'sector_name' => $employee?->sector_id
                            ? (string) $erpApi->sectorName((int) $employee->sector_id)
                            : '',
                        'sector_code' => null,
                        'designation' => $employee?->designation_name ?? '',
                        'department' => $employee?->department_name ?? '',
                        'requested_time' => trim(($inTime ? Carbon::parse($inTime)->format('H:i') : '').' / '.($outTime ? Carbon::parse($outTime)->format('H:i') : '')),
                        'date_label' => Carbon::parse($day)->format('M j, Y'),
                    ],
                ];
            }
        }

        return $out;
    }

    protected function buildFilteredQuery(?string $erpToken): Builder
    {
        $query = $this->accessControl()->applyAttendanceRequestScope(
            AttendanceRequest::query()->latest('request_date')
        );

        if (empty($this->appliedFilters)) {
            return $query;
        }

        $result = app(AttendanceRequestFilterResolver::class)->apply(
            $query,
            $this->appliedFilters,
            $erpToken
        );

        return $result['query'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildFilterSnapshot(): array
    {
        $employeeId = $this->filter_employee_id > 0
            ? $this->filter_employee_id
            : (is_numeric(trim($this->filter_employee_id_input))
                ? (int) trim($this->filter_employee_id_input)
                : null);

        return array_filter([
            'employee_id' => $employeeId > 0 ? $employeeId : null,
            'sector_id' => $this->filter_sector_id > 0 ? $this->filter_sector_id : null,
            'designation' => trim($this->filter_designation) !== '' ? trim($this->filter_designation) : null,
            'department' => trim($this->filter_department) !== '' ? trim($this->filter_department) : null,
            'date_from' => trim($this->filter_date_from) !== '' ? trim($this->filter_date_from) : null,
            'date_to' => trim($this->filter_date_to) !== '' ? trim($this->filter_date_to) : null,
            'status' => trim($this->filter_status) !== '' ? trim($this->filter_status) : null,
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * @return Collection<int, array{id: int, name: string}>
     */
    protected function loadFilterSectors(ErpApiClient $erpApi, ?string $erpSessionToken): Collection
    {
        $tokenKey = is_string($erpSessionToken) ? trim($erpSessionToken) : '';
        $cacheKey = $this->filterSectorsCacheKey($tokenKey);

        if ($cacheKey !== null && is_array($cached = SafeCache::get($cacheKey))) {
            return collect($cached);
        }

        $this->filterSectorStatus = 'ok';

        if (! $erpApi->isEnabled()) {
            $this->filterSectorStatus = 'disabled';

            return collect();
        }

        $sectors = $erpApi->getApprovedSectorsWithTokenCached(
            is_string($erpSessionToken) && trim($erpSessionToken) !== '' ? trim($erpSessionToken) : null
        );
        if ($sectors->isEmpty()) {
            $this->filterSectorStatus = 'fetch_failed';

            return collect();
        }

        $user = Auth::user();
        if ($user && ! $this->accessControl()->isPrivileged($user)) {
            $allowedIds = $this->accessControl()->managedSectorIds($user);
            $sectors = $sectors->filter(fn (array $sector) => in_array($sector['id'], $allowedIds, true))->values();
        }

        if ($sectors->isEmpty()) {
            $this->filterSectorStatus = 'fetch_failed';
        }

        if ($cacheKey !== null) {
            SafeCache::put($cacheKey, $sectors->all(), config('erp.cache_ttl'));
        }

        return $sectors;
    }

    protected function filterSectorsCacheKey(string $tokenKey): ?string
    {
        $userId = Auth::id();
        $resolvedKey = $tokenKey !== '' ? $tokenKey : 'public';

        return 'attendance_requests.filter_sectors.'.sha1($resolvedKey.':'.(string) $userId);
    }

    protected function forgetCachedFilterSectors(): void
    {
        $token = app(ErpRequestTokenResolver::class)->resolve(request());
        $tokenKey = is_string($token) ? trim($token) : '';
        $cacheKey = $this->filterSectorsCacheKey($tokenKey);

        if ($cacheKey !== null) {
            SafeCache::forget($cacheKey);
        }
    }

    protected function resetFilterEmployeeOptionsCache(): void
    {
        $this->filterEmployeeOptions = [];
        $this->filterDesignationOptions = [];
        $this->filterDepartmentOptions = [];
        $this->filterEmployeeOptionsKey = null;
    }
}
