<?php

namespace App\Services\Integration;

use App\Models\AttendanceDevice;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Services\Attendance\AttendanceRequestFilterResolver;
use App\Services\Attendance\AttendanceRequestGridPresenter;
use App\Services\AttendanceDeviceRegistryService;
use App\Services\Erp\ErpApiClient;
use App\Services\Erp\ErpRequestTokenResolver;
use App\Services\AttendanceRequestWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class AttendanceRequestIntegrationService
{
    /** True when the last HRM punch fetch failed (surfaced as a banner). */
    public bool $lastPunchFetchFailed = false;
    public function __construct(
        private AttendanceRequestWorkflowService $workflow,
        private AttendanceDeviceRegistryService $deviceRegistry,
        private AttendanceRequestGridPresenter $presenter,
        private AttendanceRequestFilterResolver $filterResolver,
        private ErpRequestTokenResolver $erpTokenResolver,
        private ErpApiClient $erpApi,
    ) {}

    public function list(Request $request): array
    {
        $query = AttendanceRequest::query()->latest('request_date');
        $erpToken = $this->resolveErpToken($request);

        if ($request->filled('deviceType')) {
            $query->where('device_type', strtolower((string) $request->input('deviceType')));
        }

        $filters = $this->mapListFilters($request);

        if ($filters !== []) {
            $result = $this->filterResolver->apply($query, $filters, $erpToken);
            $query = $result['query'];
        } elseif ($request->filled('attDate')) {
            $query->whereDate('request_date', $request->input('attDate'));
        }

        $rows = $query->paginate((int) ($request->input('limit') ?? 25));
        $gridMeta = $this->presenter->forRows($rows, $erpToken);
        $deviceStates = $this->deviceRegistry->deviceApprovalStatesForRows($rows->items());

        $localRows = collect($rows->items())
            ->map(fn (AttendanceRequest $row) => $this->transform($row, $gridMeta, $deviceStates))
            ->values()
            ->all();

        // Mobile punches live in HRM, not here. This read is strictly additive:
        // nothing below writes to either database, so a merge can never damage a
        // stored punch. Rows that only exist in HRM are marked read-only, because
        // the approval actions on this page target local ids.
        $erpRows = $this->erpPunchRows($request, $localRows);

        $merged = collect($localRows)
            ->concat($erpRows)
            ->sortByDesc(fn (array $row) => (string) ($row['attDate'] ?? ''))
            ->values()
            ->all();

        return [
            'message' => 'Attendance requests fetched successfully.',
            'data' => $merged,
            'meta' => array_merge(
                $this->paginationMeta($rows),
                [
                    'total' => $rows->total() + count($erpRows),
                    'erp_rows' => count($erpRows),
                    'warnings' => $this->enrichmentWarnings($erpToken, $gridMeta, $rows->items()),
                ]
            ),
        ];
    }

    /**
     * Punches the Android app wrote to HRM, shaped like local rows so the grid
     * can render them.
     *
     * Deliberately read-only: these ids do not exist in this database, and every
     * action on the page (supervisor/HR decision) resolves a local row. The
     * `readOnly` flag is what stops the UI from offering those actions.
     *
     * @param  array<int, array<string, mixed>>  $localRows
     * @return array<int, array<string, mixed>>
     */
    private function erpPunchRows(Request $request, array $localRows): array
    {
        if (! $this->erpApi->isEnabled()) {
            return [];
        }

        $employeeIds = $this->erpEmployeeIdsForRequest($request);
        if ($employeeIds === []) {
            return [];
        }

        $from = (string) ($request->input('from') ?? $request->input('date_from') ?? '');
        $to = (string) ($request->input('to') ?? $request->input('date_to') ?? '');

        if (trim($from) === '' || trim($to) === '') {
            $from = $to = (string) ($request->input('attDate') ?? '');
        }

        if (trim($from) === '' || trim($to) === '') {
            return [];
        }

        try {
            $punches = $this->erpApi->fetchMobileAttendanceRequests(
                $this->resolveErpToken($request),
                $employeeIds,
                $from,
                $to,
                $request->filled('sectorId') ? (int) $request->input('sectorId') : null
            );
        } catch (\Throwable $exception) {
            // A punch list must still render when HRM is unreachable, but the
            // failure has to be visible: silently returning [] made HRM punches
            // look like "nobody punched".
            \Log::warning('zkteco.hrm_punch_fetch_failed', [
                'message' => $exception->getMessage(),
            ]);
            $this->lastPunchFetchFailed = true;

            return [];
        }

        $localKeys = [];
        foreach ($localRows as $row) {
            $localKeys[($row['employee']['id'] ?? 0).'|'.($row['attDate'] ?? '')] = true;
        }

        $rows = [];
        foreach ($punches as $employeeId => $days) {
            $employee = ErpEmployee::query()->find((int) $employeeId);

            foreach ($days as $day => $punch) {
                // A punch this database already knows about (mixed device row)
                // stays as the local row; only the missing half is added.
                if (isset($localKeys[(int) $employeeId.'|'.$day])) {
                    continue;
                }

                if ($this->statusFilterExcludes($request, (string) ($punch['status'] ?? 'pending'))) {
                    continue;
                }

                $rows[] = [
                    'id' => null,
                    'readOnly' => true,
                    'source' => 'hr_mobile',
                    'employee' => [
                        'id' => (int) $employeeId,
                        'emp_id' => $employee?->emp_id,
                        'name' => $employee?->name ?? "Employee #{$employeeId}",
                        'designation' => $employee?->designation_name,
                        'department' => $employee?->department_name,
                    ],
                    'sector' => $employee?->sector_id
                        ? ['id' => (int) $employee->sector_id, 'name' => null]
                        : null,
                    'attDate' => $day,
                    'requestType' => $punch['requestType'] ?? 'self_punch',
                    'deviceType' => $punch['deviceType'] ?? 'android',
                    'deviceIdentifier' => $punch['deviceIdentifier'] ?? null,
                    'requestedInTime' => $punch['inTime'] ?? null,
                    'requestedInDeviceType' => $punch['inDeviceType'] ?? null,
                    'requestedInDeviceIdentifier' => $punch['inDeviceIdentifier'] ?? null,
                    'requestedInBiometricMethod' => $punch['inBiometricMethod'] ?? null,
                    'requestedOutTime' => $punch['outTime'] ?? null,
                    'requestedOutDeviceType' => $punch['outDeviceType'] ?? null,
                    'requestedOutDeviceIdentifier' => $punch['outDeviceIdentifier'] ?? null,
                    'requestedOutBiometricMethod' => $punch['outBiometricMethod'] ?? null,
                    'address' => $punch['address'] ?? null,
                    'reason' => null,
                    'status' => $punch['status'] ?? 'pending',
                    'workflowStage' => 'Recorded in HRM',
                    'supervisorStatus' => 'pending',
                    'supervisorRemarks' => null,
                    'supervisorActionAt' => null,
                    'supervisor' => null,
                    'hrStatus' => 'pending',
                    'hrRemarks' => null,
                    'hrActionAt' => null,
                    'deviceApproval' => ['eligible' => false, 'message' => ''],
                    'canSupervisorAct' => false,
                    'canHrApprove' => false,
                    'canHrReject' => false,
                    'createdAt' => null,
                    'updatedAt' => null,
                ];
            }
        }

        return $rows;
    }

    /**
     * Employees the request may see, resolved from the local ERP mirror. The
     * mirror is read-only here — a missing row simply means no merge this time.
     *
     * @return array<int, int>
     */
    private function erpEmployeeIdsForRequest(Request $request): array
    {
        $query = ErpEmployee::query();

        $sectorId = $request->filled('sectorId')
            ? (int) $request->input('sectorId')
            : ($request->filled('sector_id') ? (int) $request->input('sector_id') : 0);

        if ($sectorId > 0) {
            $query->where('sector_id', $sectorId);
        }

        if ($request->filled('employeeId')) {
            $query->where('erp_employee_id', (int) $request->input('employeeId'));
        }

        return $query->limit(500)->pluck('erp_employee_id')->map(fn ($id) => (int) $id)->all();
    }

    private function statusFilterExcludes(Request $request, string $status): bool
    {
        $wanted = strtolower(trim((string) $request->input('status', '')));

        return $wanted !== '' && strtolower(trim($status)) !== $wanted;
    }

    public function show(int $id, Request $request): array
    {
        $row = AttendanceRequest::query()->findOrFail($id);
        $paginator = new LengthAwarePaginator(
            [$row],
            1,
            1,
            1,
            ['path' => request()->url()]
        );
        $erpToken = $this->resolveErpToken($request);
        $gridMeta = $this->presenter->forRows($paginator, $erpToken);

        return [
            'message' => 'Attendance request fetched successfully.',
            'data' => $this->transform($row, $gridMeta, $this->deviceRegistry->deviceApprovalStatesForRows([$row])),
        ];
    }

    public function store(array $validated, Request $request): array
    {
        $model = AttendanceRequest::query()->create($validated + [
            'status' => $validated['status'] ?? 'pending',
            'supervisor_status' => 'pending',
            'hr_status' => 'pending',
            'workflow_stage' => 'Requested',
        ]);

        return [
            'message' => 'Attendance request created successfully.',
            'data' => $this->transform($model, $this->gridMetaForRow($model, $this->resolveErpToken($request)), $this->deviceRegistry->deviceApprovalStatesForRows([$model])),
        ];
    }

    public function supervisorDecision(int $id, string $decision, ?string $remarks, Request $request): array
    {
        $row = AttendanceRequest::query()->findOrFail($id);

        try {
            $row = $this->workflow->applySupervisorDecision($row, $decision, $remarks);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['decision' => [$e->getMessage()]]);
        }

        return [
            'message' => 'Team leader decision saved successfully.',
            'data' => $this->transform($row, $this->gridMetaForRow($row, $this->resolveErpToken($request)), $this->deviceRegistry->deviceApprovalStatesForRows([$row])),
        ];
    }

    public function hrDecision(int $id, string $decision, ?string $remarks, Request $request): array
    {
        $row = AttendanceRequest::query()->findOrFail($id);

        if (strtolower($decision) === 'approved') {
            $approval = $this->approvalFor($row);
            if (! $approval['eligible']) {
                throw ValidationException::withMessages(['decision' => [$approval['message']]]);
            }
        }

        try {
            $row = $this->workflow->applyHrDecision($row, $decision, $remarks);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['decision' => [$e->getMessage()]]);
        }

        return [
            'message' => 'HR decision saved successfully.',
            'data' => $this->transform($row, $this->gridMetaForRow($row, $this->resolveErpToken($request)), $this->deviceRegistry->deviceApprovalStatesForRows([$row])),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $gridMeta
     * @param  array<int, array{eligible: bool, message: string}>  $deviceStates
     * @return array<string, mixed>
     */
    private function transform(AttendanceRequest $row, array $gridMeta, array $deviceStates = []): array
    {
        $meta = $gridMeta[$row->id] ?? [];
        $deviceApproval = $this->withAndroidDeviceRule(
            $row,
            $deviceStates[$row->id] ?? $this->deviceRegistry->deviceApprovalStateForAttendanceRequest($row)
        );

        $status = strtolower((string) $row->status);
        $supervisorStatus = strtolower((string) ($row->supervisor_status ?? 'pending'));
        $supervisorReady = in_array($supervisorStatus, ['approved', 'skipped'], true);

        return [
            'id' => $row->id,
            'employee' => [
                'id' => (int) ($meta['erp_employee_id'] ?? $row->employee_id),
                'emp_id' => $meta['emp_id'] ?? null,
                'name' => $meta['employee_name'] ?? "Employee #{$row->employee_id}",
                'designation' => $this->metaValue($meta['designation'] ?? null),
                'department' => $this->metaValue($meta['department'] ?? null),
            ],
            'sector' => $row->sector_id
                ? [
                    'id' => (int) $row->sector_id,
                    'name' => $this->metaValue($meta['sector_name'] ?? null),
                ]
                : null,
            'attDate' => $row->request_date
                ? Carbon::parse($row->request_date)->format('Y-m-d')
                : null,
            'requestType' => $row->request_type,
            'deviceType' => $row->device_type,
            'deviceIdentifier' => $row->device_identifier,
            'requestedInTime' => $row->requested_in_time?->format('Y-m-d H:i:s'),
            'requestedInDeviceType' => null,
            'requestedInDeviceIdentifier' => null,
            'requestedOutTime' => $row->requested_out_time?->format('Y-m-d H:i:s'),
            'requestedOutDeviceType' => null,
            'requestedOutDeviceIdentifier' => null,
            'address' => null,
            'reason' => $row->reason,
            'status' => $row->status,
            'workflowStage' => $this->workflow->workflowStageLabel($row),
            'supervisorStatus' => $row->supervisor_status ?? 'pending',
            'supervisorRemarks' => $row->supervisor_remarks,
            'supervisorActionAt' => null,
            'supervisor' => null,
            'hrStatus' => $row->hr_status ?? 'pending',
            'hrRemarks' => $row->hr_remarks,
            'hrActionAt' => null,
            'deviceApproval' => $deviceApproval,
            'canSupervisorAct' => $status === 'pending'
                && ($supervisorStatus === 'pending' || $supervisorStatus === ''),
            'canHrApprove' => $status === 'pending'
                && $supervisorReady
                && $deviceApproval['eligible'],
            'canHrReject' => $status === 'pending' && $supervisorReady,
            'createdAt' => $row->created_at?->format('Y-m-d H:i:s'),
            'updatedAt' => $row->updated_at?->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @return array{eligible: bool, message: string}
     */
    private function approvalFor(AttendanceRequest $row): array
    {
        $state = $this->deviceRegistry->deviceApprovalStatesForRows([$row])[$row->id]
            ?? ['eligible' => false, 'message' => 'Source device is not registered yet.'];

        return $this->withAndroidDeviceRule($row, $state);
    }

    /**
     * Product rule: Android device approval is not mandatory, so only a rejected
     * device blocks the day. A pending, ignored or unregistered device stays
     * informational — the message still shows the provenance to the reviewer.
     *
     * @param  array{eligible: bool, message: string}  $state
     * @return array{eligible: bool, message: string}
     */
    private function withAndroidDeviceRule(AttendanceRequest $row, array $state): array
    {
        if ($state['eligible']) {
            return $state;
        }

        $deviceType = strtolower((string) ($row->device_type ?? ''));
        if ($deviceType !== 'android' && $deviceType !== 'mixed') {
            return $state;
        }

        $identifier = trim((string) ($row->device_identifier ?? ''));
        $deviceStatus = $identifier === '' ? null : AttendanceDevice::query()
            ->where('device_type', 'android')
            ->where(function ($query) use ($identifier): void {
                $query->where('device_identifier', $identifier)->orWhere('device_sn', $identifier);
            })
            ->value('status');

        if ($deviceStatus !== null && strtolower((string) $deviceStatus) === 'rejected') {
            return ['eligible' => false, 'message' => 'Source device was rejected.'];
        }

        return ['eligible' => true, 'message' => $state['message']];
    }

    /**
     * @return array<string, int>
     */
    private function paginationMeta(LengthAwarePaginator $rows): array
    {
        return [
            'total' => $rows->total(),
            'current_page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(),
            'per_page' => $rows->perPage(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function gridMetaForRow(AttendanceRequest $row, ?string $erpToken): array
    {
        $paginator = $this->singlePaginator($row);

        return $this->presenter->forRows($paginator, $erpToken);
    }

    private function singlePaginator(AttendanceRequest $row): LengthAwarePaginator
    {
        return new LengthAwarePaginator([$row], 1, 1, 1, ['path' => request()->url()]);
    }

    private function resolveErpToken(Request $request): ?string
    {
        return $this->erpTokenResolver->resolve($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapListFilters(Request $request): array
    {
        $from = $request->input('from') ?? $request->input('date_from');
        $to = $request->input('to') ?? $request->input('date_to');

        $sectorId = null;
        if ($request->filled('sectorId')) {
            $sectorId = (int) $request->input('sectorId');
        } elseif ($request->filled('sector_id')) {
            $sectorId = (int) $request->input('sector_id');
        }

        return array_filter([
            'employee_id' => $request->filled('employeeId') ? (int) $request->input('employeeId') : null,
            'sector_id' => $sectorId > 0 ? $sectorId : null,
            'designation' => $request->filled('designation') ? trim((string) $request->input('designation')) : null,
            'department' => $request->filled('department') ? trim((string) $request->input('department')) : null,
            'date_from' => is_string($from) && trim($from) !== '' ? trim($from) : null,
            'date_to' => is_string($to) && trim($to) !== '' ? trim($to) : null,
            'status' => $request->filled('status') ? strtolower((string) $request->input('status')) : null,
        ], fn ($value) => $value !== null && $value !== '');
    }

    private function metaValue(?string $value): ?string
    {
        $value = trim((string) $value);

        return ($value === '' || $value === '—') ? null : $value;
    }

    /**
     * @param  array<int, AttendanceRequest>  $rows
     * @return array<int, string>
     */
    private function enrichmentWarnings(?string $erpToken, array $gridMeta, array $rows): array
    {
        if (! config('erp.enabled') || config('erp.base_url') === '') {
            return [];
        }

        $warnings = [];

        foreach ($rows as $row) {
            $meta = $gridMeta[$row->id] ?? [];
            $missingSector = $row->sector_id && ($meta['sector_name'] ?? '—') === '—';
            $missingEmployeeMeta = ($meta['designation'] ?? '—') === '—' || ($meta['department'] ?? '—') === '—';

            if ($missingSector || $missingEmployeeMeta) {
                $warnings[] = 'Some rows are missing sector/designation/department metadata from ERP. Verify ERP_API_BASE_URL, employee facility data, and that hrm master-data routes are reachable.';
                break;
            }
        }

        return $warnings;
    }
}
