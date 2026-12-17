<?php

namespace App\Livewire\MachinesAttendance;

use App\Http\Controllers\Api\Attendance\EmployeeFacilityProxyController;
use App\Http\Controllers\Api\Attendance\SectorProxyController;
use App\Http\Controllers\Api\Attendance\TeamAttendanceDetailsController;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Services\Erp\ErpApiClient;
use App\Services\Erp\ErpAuthBridge;
use Illuminate\Http\Request;
use Livewire\Component;

class SingleEmployeeAttendanceDetailsPage extends Component
{
    use InteractsWithAccessControl;

    public string $startDate = '';

    public string $endDate = '';

    public ?int $sectorId = null;

    public ?int $employeeId = null;

    public int $page = 1;

    public int $perPage = 100;

    public bool $filterApplied = false;

    public bool $loading = false;

    /** @var array<int, array<string, mixed>> */
    public array $employees = [];

    public array $meta = [
        'total' => 0,
        'page' => 1,
        'per_page' => 100,
        'last_page' => 1,
    ];

    public string $errorMessage = '';

    /** @var array<int, array{id: int, name: string, sectorCode?: int|null}> */
    public array $sectors = [];

    /** @var array<int, array{id: int, name: string}> */
    public array $employeeOptions = [];

    /**
     * Per-employee HRM shift, keyed by employee (device PIN) id.
     *
     * @var array<int, array{name: string|null, start_time: string|null, end_time: string|null, grace_minutes: int, label: string}>
     */
    public array $shiftWindows = [];

    /** @var array<int, bool> */
    public array $expanded = [];

    public function mount(): void
    {
        $this->startDate = now()->subMonth()->toDateString();
        $this->endDate = now()->toDateString();
        $this->loadSectors();
    }

    public function updatedSectorId(): void
    {
        $this->employeeId = null;
        $this->loadEmployeeOptions();
    }

    public function applyFilter(): void
    {
        $this->page = 1;
        $this->filterApplied = true;
        $this->expanded = [];
        $this->loadTeam();
    }

    /**
     * Fill the draft date range from a quick preset. Only the dates change; the
     * grid still waits for Apply filter, exactly like a manual edit does.
     */
    public function applyDatePreset(string $preset): void
    {
        $today = now();

        [$start, $end] = match ($preset) {
            'today' => [$today->copy(), $today->copy()],
            'last7' => [$today->copy()->subDays(6), $today->copy()],
            'this_month' => [$today->copy()->startOfMonth(), $today->copy()],
            default => [$today->copy()->subDays(29), $today->copy()],
        };

        $this->startDate = $start->toDateString();
        $this->endDate = $end->toDateString();
    }

    public function goToPage(int $page): void
    {
        $lastPage = max(1, (int) ($this->meta['last_page'] ?? 1));
        $page = max(1, min($page, $lastPage));
        if ($page === $this->page) {
            return;
        }
        $this->page = $page;
        $this->expanded = [];
        if ($this->filterApplied) {
            $this->loadTeam();
        }
    }

    public function updatedPerPage(): void
    {
        $this->perPage = max(1, min(500, (int) $this->perPage));
        $this->page = 1;
        $this->expanded = [];
        if ($this->filterApplied) {
            $this->loadTeam();
        }
    }

    public function toggleExpand(int $employeeId): void
    {
        if (isset($this->expanded[$employeeId])) {
            unset($this->expanded[$employeeId]);
        } else {
            $this->expanded[$employeeId] = true;
        }
    }

    public function loadTeam(): void
    {
        $this->loading = true;
        $this->errorMessage = '';

        $token = $this->erpToken();
        if ($token === '') {
            $this->errorMessage = 'ERP session token is not available. Log in again to load team attendance.';
            $this->employees = [];
            $this->loading = false;

            return;
        }

        $query = [
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
            'page' => $this->page,
            'per_page' => $this->perPage,
        ];

        if ($this->sectorId) {
            $query['sector_id'] = $this->sectorId;
        }

        if ($this->employeeId) {
            $query['employee_ids'] = [$this->employeeId];
        }

        $response = app(TeamAttendanceDetailsController::class)
            ->index($this->authenticatedRequest('/api/v1/team-attendance-details', $query));

        $this->loading = false;

        if ($response->getStatusCode() !== 200) {
            $body = json_decode($response->getContent(), true);
            $this->errorMessage = is_array($body) ? ($body['message'] ?? 'Failed to load team attendance.') : 'Failed to load team attendance.';
            $this->employees = [];

            return;
        }

        $payload = json_decode($response->getContent(), true);
        $data = is_array($payload) ? ($payload['data'] ?? []) : [];
        $this->employees = $data['employees'] ?? [];
        $this->shiftWindows = $this->resolveShiftWindows($this->employees);
        $this->meta = $data['meta'] ?? $this->meta;
        if (isset($this->meta['page'])) {
            $this->page = (int) $this->meta['page'];
        }
    }

    /**
     * Per-employee shift straight from HRM. Cheap on repeat lookups: the ERP
     * client caches each PIN's window for five minutes.
     *
     * @param  array<int, array<string, mixed>>  $employees
     * @return array<int, array{name: string|null, start_time: string|null, end_time: string|null, grace_minutes: int, label: string}>
     */
    private function resolveShiftWindows(array $employees): array
    {
        $erpApi = app(ErpApiClient::class);
        $windows = [];

        foreach ($employees as $row) {
            $eid = (int) ($row['employeeId'] ?? 0);
            if ($eid <= 0 || isset($windows[$eid])) {
                continue;
            }

            $window = $erpApi->employeeShiftWindow((string) $eid);
            $shift = is_array($window['shift'] ?? null) ? $window['shift'] : null;

            $start = is_string($shift['start_time'] ?? null) ? substr(trim((string) $shift['start_time']), 0, 5) : null;
            $end = is_string($shift['end_time'] ?? null) ? substr(trim((string) $shift['end_time']), 0, 5) : null;
            $grace = max(0, (int) ($window['grace_minutes'] ?? 0));

            $windows[$eid] = [
                'name' => $shift['name'] ?? null,
                'start_time' => $start !== '' ? $start : null,
                'end_time' => $end !== '' ? $end : null,
                'grace_minutes' => $grace,
                'label' => $start !== null && $start !== ''
                    ? trim(($shift['name'] ?? 'Shift').' '.$start.'–'.($end ?? '?').' · grace '.$grace.'m')
                    : 'No shift on file',
            ];
        }

        return $windows;
    }

    public function loadSectors(): void
    {
        $token = $this->erpToken();
        if ($token === '') {
            $this->sectors = [];

            return;
        }

        $response = app(SectorProxyController::class)
            ->getSectorList($this->authenticatedRequest('/api/v1/getsectorlisturl'));

        if ($response->getStatusCode() !== 200) {
            $this->sectors = [];

            return;
        }

        $payload = json_decode($response->getContent(), true);
        $rows = is_array($payload) ? ($payload['data'] ?? $payload) : [];
        if (! is_array($rows)) {
            $this->sectors = [];

            return;
        }

        $this->sectors = collect($rows)->map(function ($row) {
            // The ERP sector payload carries HRM's portable `sectorCode`; it is
            // read-only here and only used to label the picker.
            $code = $row['sectorCode'] ?? $row['sector_code'] ?? null;
            $code = is_numeric($code) && (int) $code > 0 ? (int) $code : null;

            return [
                'id' => (int) ($row['id'] ?? 0),
                'name' => (string) ($row['name'] ?? $row['messName'] ?? ''),
                'sectorCode' => $code,
            ];
        })->filter(fn ($row) => $row['id'] > 0)->values()->all();
    }

    public function loadEmployeeOptions(): void
    {
        $this->employeeOptions = [];

        if (! $this->sectorId) {
            return;
        }

        $token = $this->erpToken();
        if ($token === '') {
            return;
        }

        $query = [
            'sectorId' => $this->sectorId,
            'status' => 'approved',
            'page' => 1,
        ];

        $response = app(EmployeeFacilityProxyController::class)
            ->index($this->authenticatedRequest('/api/v1/empfacility', $query));

        if ($response->getStatusCode() !== 200) {
            return;
        }

        $payload = json_decode($response->getContent(), true);
        $rows = $this->unwrapEmployeeFacilityRows(is_array($payload) ? $payload : []);

        $this->employeeOptions = collect($rows)->map(function ($row) {
            return [
                'id' => (int) ($row['employeeId'] ?? 0),
                'name' => (string) ($row['employeeName'] ?? ''),
            ];
        })->filter(fn ($row) => $row['id'] > 0)->values()->all();
    }

    private function erpToken(): string
    {
        $token = app(ErpAuthBridge::class)->getTokenFromSession(request());

        return is_string($token) ? $token : '';
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function authenticatedRequest(string $uri, array $query = []): Request
    {
        $request = Request::create($uri, 'GET', $query);
        $token = $this->erpToken();
        if ($token !== '') {
            $request->headers->set('Authorization', 'Bearer '.$token);
        }

        return $request;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    private function unwrapEmployeeFacilityRows(array $payload): array
    {
        if (isset($payload['data']['data']) && is_array($payload['data']['data'])) {
            return $payload['data']['data'];
        }
        if (isset($payload['data']) && is_array($payload['data'])) {
            return array_is_list($payload['data']) ? $payload['data'] : [];
        }

        return [];
    }

    public function render()
    {
        return view('livewire.machines-attendance.single-employee-attendance-details-page')
            ->layout('layouts.app');
    }
}
