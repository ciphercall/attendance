<?php

namespace App\Livewire\Zkteco;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceDevice;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\HikvisionDeviceUser;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceUser;
use App\Services\Devices\Adapters\HikvisionUserSyncAdapter;
use App\Services\Erp\ErpApiClient;
use App\Services\Erp\ErpRequestTokenResolver;
use App\Services\ZKTeco\DeviceCommandQueue;
use App\Services\ZKTeco\ZktecoDashboardService;
use App\Support\SafeCache;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithPagination;

class RegisterUserPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public int $sector_id = 0;

    public string $sector_search = '';

    public string $device_sn = '';

    public string $device_search = '';

    public int $employee_id = 0;

    public string $employee_search = '';

    public string $employee_label = '';

    public string $name = '';

    public bool $is_new_user = false;

    public ?int $manual_pin = null;

    public string $new_user_name = '';

    public int $step = 1;

    public ?int $pendingPin = null;

    public string $pendingDeviceSn = '';

    public ?int $editingUserId = null;

    public string $editingName = '';

    public string $editingStatus = 'active';

    public string $sectorStatus = 'ok';

    public string $employeeStatus = 'ok';

    /** @var array<int, array{id: int, name: string, sectorCode?: int|null}> */
    public array $sectorOptions = [];

    /** @var array<int, array{sn: string, label: string, search: string}> */
    public array $deviceOptions = [];

    /** @var array<int, array{id: int, name: string, emp_code?: string|null, designation?: string|null}> */
    public array $employeeOptions = [];

    public ?string $employeeOptionsKey = null;

    public function mount(): void
    {
        $this->loadSectorOptions();
    }

    public function retryErpLoad(): void
    {
        $this->forgetCachedSectorOptions();
        $this->loadSectorOptions();
    }

    public function selectSector(int $id, string $label): void
    {
        $this->sector_id = $id;
        $this->sector_search = $label;
        $this->clearDeviceSelection();
        $this->clearEmployeeState();
        $this->refreshDeviceOptions();
        $this->ensureEmployeeOptions();
    }

    public function clearSector(): void
    {
        $this->sector_id = 0;
        $this->sector_search = '';
        $this->clearDeviceSelection();
        $this->clearEmployeeState();
        $this->deviceOptions = [];
    }

    public function selectDevice(string $sn, string $label): void
    {
        $this->device_sn = $sn;
        $this->device_search = $label;
    }

    public function clearDevice(): void
    {
        $this->clearDeviceSelection();
    }

    public function updatedSectorId(): void
    {
        if ($this->sector_id > 0) {
            foreach ($this->sectorOptions as $sector) {
                if ((int) ($sector['id'] ?? 0) === $this->sector_id) {
                    $this->sector_search = $this->sectorOptionLabel($sector);
                    break;
                }
            }
        } else {
            $this->sector_search = '';
        }

        $this->clearDeviceSelection();
        $this->clearEmployeeState();
        $this->refreshDeviceOptions();
        $this->ensureEmployeeOptions();
    }

    public function ensureEmployeeOptions(): void
    {
        if ($this->sector_id <= 0) {
            return;
        }

        $key = 'sector:'.$this->sector_id;
        if ($this->employeeOptionsKey === $key && $this->employeeOptions !== []) {
            return;
        }

        $erpApi = app(ErpApiClient::class);
        $erpSessionToken = app(ErpRequestTokenResolver::class)->resolve(request());

        $this->employeeStatus = 'ok';

        if (! $erpApi->isEnabled()) {
            $this->employeeStatus = 'disabled';
            $this->resetEmployeeOptionsCache();

            return;
        }

        $resolvedToken = is_string($erpSessionToken) && trim($erpSessionToken) !== ''
            ? trim($erpSessionToken)
            : null;

        $employees = $erpApi->employeesForFilter($resolvedToken, $this->sector_id, 500);

        if ($employees->isEmpty()) {
            $employees = $erpApi->searchEmployeesWithToken($resolvedToken, '', $this->sector_id, 500);

            if ($erpApi->lastEmployeeSearchSource() === null) {
                $this->employeeStatus = 'fetch_failed';
            } elseif ($employees->isEmpty()) {
                $this->employeeStatus = 'no_results';
            } elseif ($erpApi->lastEmployeeSearchUsedFallback()) {
                $this->employeeStatus = 'sector_filter_unavailable';
            }
        }

        $this->employeeOptions = $employees->values()->all();
        $this->employeeOptionsKey = $key;
    }

    public function updatedEmployeeSearch(): void
    {
        if ($this->employee_search === $this->employee_label) {
            return;
        }

        if ($this->is_new_user) {
            $this->resetNewUserState();
        }

        if ($this->employee_id > 0) {
            $this->employee_id = 0;
            $this->employee_label = '';
            $this->name = '';
        }
    }

    public function selectEmployee(int $employeeId, string $label, string $name): void
    {
        $this->is_new_user = false;
        $this->manual_pin = null;
        $this->new_user_name = '';
        $this->employee_id = $employeeId;
        $this->employee_label = $label;
        $this->employee_search = $label;
        $this->name = $name;
    }

    public function selectNewUser(): void
    {
        $this->is_new_user = true;
        $this->employee_id = 0;
        $this->new_user_name = trim($this->employee_search);
        $this->employee_label = 'New user: '.$this->new_user_name;
        $this->name = $this->new_user_name;
    }

    public function clearEmployeeSelection(): void
    {
        $this->clearEmployeeState();
    }

    public function getShowNewUserOptionProperty(): bool
    {
        if ($this->is_new_user || $this->employee_id > 0 || $this->sector_id <= 0) {
            return false;
        }

        $term = trim($this->employee_search);
        if ($term === '' || $this->employee_search === $this->employee_label) {
            return false;
        }

        if ($this->employeeStatus === 'fetch_failed' || $this->employeeStatus === 'disabled' || $this->employeeStatus === 'missing_session_token') {
            return false;
        }

        return ! $this->employeeSearchTermMatchesAny($term);
    }

    public function getIsUpdateOnDeviceProperty(): bool
    {
        if ($this->is_new_user || $this->device_sn === '' || $this->employee_id <= 0) {
            return false;
        }

        return $this->employeeExistsOnSelectedDevice($this->employee_id);
    }

    /**
     * True when the employee is already on the selected device, whichever vendor it
     * is. Checking only ZktecoDeviceUser made a Hikvision re-registration offer
     * "Register" instead of "Update on Device".
     */
    protected function employeeExistsOnSelectedDevice(int $employeeId): bool
    {
        if ($this->selectedVendor() === 'hikvision') {
            $deviceId = $this->selectedHikvisionDeviceId();
            if ($deviceId === null) {
                return false;
            }

            return HikvisionDeviceUser::query()
                ->where('device_id', $deviceId)
                ->where(function ($query) use ($employeeId): void {
                    $query->where('employee_no', (string) $employeeId)
                        ->orWhere('employee_id', $employeeId);
                })
                ->exists();
        }

        return ZktecoDeviceUser::query()
            ->where('device_sn', $this->device_sn)
            ->where('pin', $employeeId)
            ->exists();
    }

    public function getCanSubmitRegistrationProperty(): bool
    {
        if ($this->sector_id <= 0 || $this->device_sn === '') {
            return false;
        }

        if ($this->is_new_user) {
            return trim($this->employee_search) !== '';
        }

        return $this->employee_id > 0;
    }

    public function updatedEmployeeId(): void
    {
        if ($this->employee_id <= 0 || $this->is_new_user) {
            return;
        }

        $erpSessionToken = app(ErpRequestTokenResolver::class)->resolve(request());
        $resolvedToken = is_string($erpSessionToken) && trim($erpSessionToken) !== ''
            ? trim($erpSessionToken)
            : null;
        $employee = app(ErpApiClient::class)->findEmployeeWithToken(
            $resolvedToken,
            $this->employee_id,
            $this->sector_id > 0 ? $this->sector_id : null
        );

        if ($employee) {
            $this->name = (string) $employee['name'];
        }
    }

    public function register(): void
    {
        $this->authorizePermission('zkteco.register.view');

        $erpSessionToken = app(ErpRequestTokenResolver::class)->resolve(request());
        $this->accessControl()->assertSectorAccess($this->sector_id, Auth::user(), $erpSessionToken);

        $device = $this->scopedDevices()
            ->where('sector_id', $this->sector_id)
            ->where(function ($q) {
                $q->where('device_sn', $this->device_sn)
                    ->orWhere('device_identifier', $this->device_sn);
            })
            ->firstOrFail();

        if ($this->is_new_user) {
            $this->validate([
                'device_sn' => ['required', 'string'],
                'sector_id' => ['required', 'integer', 'min:1'],
                'employee_search' => ['required', 'string', 'min:1'],
                'new_user_name' => ['nullable', 'string', 'max:255'],
                'manual_pin' => ['nullable', 'integer', 'min:1', 'max:999999'],
            ]);

            $pin = ($this->manual_pin !== null && $this->manual_pin > 0)
                ? (int) $this->manual_pin
                : $this->nextGlobalPin();

            if ($this->pinExistsOnDevice($device, $pin)) {
                $this->addError('manual_pin', 'PIN already exists on this device.');

                return;
            }

            $name = trim($this->new_user_name ?: $this->employee_search ?: 'User '.$pin);

            if (! $this->queueRegistration($device, $pin, $name)) {
                $this->addError('device_sn', 'Hikvision PushSDK is not connected for this device yet.');

                return;
            }
        } else {
            $this->validate([
                'device_sn' => ['required', 'string'],
                'sector_id' => ['required', 'integer', 'min:1'],
                'employee_id' => ['required', 'integer', 'min:1'],
                'name' => ['nullable', 'string'],
            ]);

            $erp = app(ErpApiClient::class);
            $employee = $erp->findEmployeeWithToken($erpSessionToken, $this->employee_id, $this->sector_id);
            $name = $this->name !== '' ? $this->name : ($employee['name'] ?? 'Employee #'.$this->employee_id);

            $pin = $this->employee_id;

            if (! $this->queueRegistration($device, $pin, $name)) {
                $this->addError('device_sn', 'Hikvision PushSDK is not connected for this device yet.');

                return;
            }
        }

        $this->pendingPin = $pin;
        $this->pendingDeviceSn = (string) ($device->device_sn ?: $device->device_identifier);
        $this->step = 2;
        session()->flash('status', 'User registration queued to device.');
        $this->reset(['employee_id', 'name', 'employee_search', 'employee_label']);
        $this->clearEmployeeState();
    }

    public function syncDevice(): void
    {
        $this->authorizePermission('zkteco.register.view');
        if ($this->device_sn === '') {
            return;
        }

        $device = $this->scopedDevices()
            ->where('sector_id', $this->sector_id)
            ->where(function ($query): void {
                $query->where('device_sn', $this->device_sn)
                    ->orWhere('device_identifier', $this->device_sn);
            })
            ->first();

        if ($device !== null && $device->device_type === 'hikvision') {
            app(HikvisionUserSyncAdapter::class)->query($device);
            session()->flash('status', 'Hikvision device user sync queued.');

            return;
        }

        app(DeviceCommandQueue::class)->queueUsersQuery($this->device_sn);
        session()->flash('status', 'Device user sync queued.');
    }

    /**
     * A PIN must be unique on the target device, whichever vendor it is.
     */
    protected function pinExistsOnDevice(AttendanceDevice $device, int $pin): bool
    {
        if ($device->device_type === 'hikvision') {
            $hikvision = HikvisionDevice::query()->where('attendance_device_id', $device->id)->first();
            $deviceId = (string) ($hikvision?->device_id ?? $device->device_identifier);

            return HikvisionDeviceUser::query()
                ->where('device_id', $deviceId)
                ->where('employee_no', (string) $pin)
                ->exists();
        }

        return ZktecoDeviceUser::query()
            ->where('device_sn', $device->device_sn)
            ->where('pin', $pin)
            ->exists();
    }

    protected function queueRegistration(AttendanceDevice $device, int $pin, string $name): bool
    {
        if ($device->device_type === 'hikvision') {
            return app(HikvisionUserSyncAdapter::class)->push($device, $pin, $name);
        }

        app(DeviceCommandQueue::class)->queueUserRegistration([
            'device_sn' => $device->device_sn,
            'sector_id' => $this->sector_id,
            'employeeId' => $pin,
            'pin' => $pin,
            'name' => $name,
        ]);

        return true;
    }

    public function deleteUser(int $id): void
    {
        $this->authorizePermission('zkteco.register.view');
        $user = ZktecoDeviceUser::query()->findOrFail($id);
        app(DeviceCommandQueue::class)->queueUserDeletionAndRemoveFromDatabase($user);
        session()->flash('status', 'User deleted and device command queued.');
    }

    public function editUser(int $id): void
    {
        $this->authorizePermission('zkteco.register.view');
        $user = ZktecoDeviceUser::query()->findOrFail($id);
        $this->editingUserId = $user->id;
        $this->editingName = (string) $user->name;
        $this->editingStatus = (string) ($user->status ?? 'active');
    }

    public function saveUser(): void
    {
        $this->authorizePermission('zkteco.register.view');
        if (! $this->editingUserId) {
            return;
        }

        $this->validate([
            'editingName' => ['required', 'string', 'max:255'],
            'editingStatus' => ['required', 'string', 'max:64'],
        ]);

        $user = ZktecoDeviceUser::query()->findOrFail($this->editingUserId);
        $user->update([
            'name' => $this->editingName,
            'status' => $this->editingStatus,
        ]);

        app(DeviceCommandQueue::class)->queueUserRegistration([
            'device_sn' => $user->device_sn,
            'employeeId' => $user->employee_id,
            'pin' => (int) $user->pin,
            'name' => $user->name,
        ]);

        $this->cancelEdit();
        session()->flash('status', 'User updated and sync queued.');
    }

    public function cancelEdit(): void
    {
        $this->reset(['editingUserId', 'editingName', 'editingStatus']);
        $this->editingStatus = 'active';
    }

    public function resetWizard(): void
    {
        $this->step = 1;
        $this->pendingPin = null;
        $this->pendingDeviceSn = '';
    }

    public function getCommandSummaryProperty(): array
    {
        if (! $this->pendingPin || $this->pendingDeviceSn === '') {
            return ['pending' => 0, 'sent' => 0, 'acked' => 0, 'failed' => 0];
        }

        $device = $this->scopedDevices()
            ->where(function ($query): void {
                $query->where('device_sn', $this->pendingDeviceSn)
                    ->orWhere('device_identifier', $this->pendingDeviceSn);
            })
            ->first();

        if ($device !== null && $device->device_type === 'hikvision') {
            $hikvision = HikvisionDevice::query()->where('attendance_device_id', $device->id)->first();
            $deviceId = (string) ($hikvision?->device_id ?? $device->device_identifier);

            $summary = ['pending' => 0, 'sent' => 0, 'acked' => 0, 'failed' => 0];

            $commands = HikvisionDeviceCommand::query()
                ->where('device_id', $deviceId)
                ->where('employee_no', (string) $this->pendingPin)
                ->latest()
                ->limit(20)
                ->get(['status']);

            foreach ($commands as $command) {
                $status = strtolower((string) $command->status);
                if (array_key_exists($status, $summary)) {
                    $summary[$status]++;
                }
            }

            return $summary;
        }

        return app(ZktecoDashboardService::class)->commandSummaryForUser($this->pendingDeviceSn, $this->pendingPin);
    }

    public function checkCommandProgress(): void
    {
        if ($this->step !== 2) {
            return;
        }
        if (($this->commandSummary['acked'] ?? 0) > 0 && ($this->commandSummary['pending'] ?? 0) === 0) {
            $this->step = 3;
        }
    }

    protected function nextGlobalPin(): int
    {
        $max = (int) ZktecoDeviceUser::query()->max('pin');

        return $max > 0 ? $max + 1 : 1;
    }

    protected function resetNewUserState(): void
    {
        $this->is_new_user = false;
        $this->manual_pin = null;
        $this->new_user_name = '';
    }

    protected function clearDeviceSelection(): void
    {
        $this->device_sn = '';
        $this->device_search = '';
    }

    protected function clearEmployeeState(): void
    {
        $this->employee_id = 0;
        $this->employee_label = '';
        $this->employee_search = '';
        $this->name = '';
        $this->employeeStatus = 'ok';
        $this->employeeOptions = [];
        $this->employeeOptionsKey = null;
        $this->resetNewUserState();
    }

    protected function resetEmployeeOptionsCache(): void
    {
        $this->employeeOptions = [];
        $this->employeeOptionsKey = null;
    }

    /**
     * One label format for the sector combobox: `Name (code)` when the ERP sent
     * HRM's portable `sectorCode`, plain `Name` when it did not yet.
     *
     * @param  array{id?: int, name?: string, sectorCode?: int|null}  $sector
     */
    protected function sectorOptionLabel(array $sector): string
    {
        $name = trim((string) ($sector['name'] ?? ''));
        $code = $sector['sectorCode'] ?? null;

        return $code !== null && $code !== '' ? $name.' ('.$code.')' : $name;
    }

    protected function employeeSearchTermMatchesAny(string $term): bool
    {
        $needle = mb_strtolower($term);

        foreach ($this->employeeOptions as $employee) {
            $blob = mb_strtolower(implode(' ', array_filter([
                $employee['name'] ?? '',
                $employee['emp_code'] ?? '',
                (string) ($employee['id'] ?? ''),
                $employee['designation'] ?? '',
            ])));

            if ($blob !== '' && str_contains($blob, $needle)) {
                return true;
            }
        }

        return false;
    }

    protected function refreshDeviceOptions(): void
    {
        if ($this->sector_id <= 0) {
            $this->deviceOptions = [];

            return;
        }

        $this->deviceOptions = $this->scopedDevices()
            ->where('sector_id', $this->sector_id)
            ->get()
            ->map(fn (AttendanceDevice $device) => [
                'sn' => (string) $device->device_sn,
                'label' => (string) ($device->device_name ?? $device->device_sn),
                'search' => strtolower(implode(' ', array_filter([
                    (string) $device->device_sn,
                    (string) ($device->device_name ?? ''),
                    (string) ($device->device_identifier ?? ''),
                ]))),
            ])
            ->values()
            ->all();
    }

    protected function scopedDevices()
    {
        return $this->accessControl()->applySectorScope(
            AttendanceDevice::query()
                ->whereIn('device_type', ['zkteco', 'hikvision'])
                ->where('status', 'approved')
        );
    }

    /**
     * The AttendanceDevice row for the current selection. `device_sn` holds a serial
     * for both vendors, so match either column rather than assuming one.
     */
    protected function selectedDevice(): ?AttendanceDevice
    {
        if ($this->device_sn === '') {
            return null;
        }

        return $this->scopedDevices()
            ->where(function ($query): void {
                $query->where('device_sn', $this->device_sn)
                    ->orWhere('device_identifier', $this->device_sn);
            })
            ->first();
    }

    /**
     * Hikvision user/command tables key on `device_id`, not the attendance serial.
     * Resolve it through the linked HikvisionDevice row.
     */
    protected function selectedHikvisionDeviceId(): ?string
    {
        $device = $this->selectedDevice();
        if ($device === null || $device->device_type !== 'hikvision') {
            return null;
        }

        $hikvision = HikvisionDevice::query()
            ->where('attendance_device_id', $device->id)
            ->first();

        if ($hikvision !== null) {
            return (string) $hikvision->device_id;
        }

        // Fall back to the serial when the link row is missing.
        return (string) ($device->device_identifier ?: $device->device_sn);
    }

    protected function selectedVendor(): string
    {
        return (string) ($this->selectedDevice()?->device_type ?? '');
    }

    /**
     * Projects both vendor user tables onto one row shape so the view renders a
     * single loop. Hikvision has no `pin`/`device_sn`; it uses `employee_no`/`device_id`.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function registeredUserRows(): array
    {
        $vendor = $this->selectedVendor();
        $rows = [];

        if ($vendor !== 'hikvision') {
            $zkteco = ZktecoDeviceUser::query()
                ->when($this->device_sn !== '', fn ($q) => $q->where('device_sn', $this->device_sn))
                ->latest()
                ->limit(200)
                ->get();

            foreach ($zkteco as $user) {
                $rows[] = [
                    'id' => $user->id,
                    'vendor' => 'zkteco',
                    'name' => (string) ($user->name ?: 'PIN '.$user->pin),
                    'employee_id' => $user->employee_id,
                    'pin' => $user->pin,
                    'device' => (string) $user->device_sn,
                    'privilege' => (int) ($user->privilege ?? 0),
                    'status' => (string) ($user->status ?? 'active'),
                    'registered_at' => $user->updated_at,
                ];
            }
        }

        if ($vendor !== 'zkteco') {
            $deviceId = $vendor === 'hikvision' ? $this->selectedHikvisionDeviceId() : null;

            $hikvision = HikvisionDeviceUser::query()
                ->when($deviceId !== null, fn ($q) => $q->where('device_id', $deviceId))
                ->latest()
                ->limit(200)
                ->get();

            foreach ($hikvision as $user) {
                $rows[] = [
                    'id' => $user->id,
                    'vendor' => 'hikvision',
                    'name' => (string) ($user->name ?: 'Employee '.$user->employee_no),
                    'employee_id' => $user->employee_id ?? $user->employee_no,
                    'pin' => $user->employee_no,
                    'device' => (string) $user->device_id,
                    'privilege' => (int) ($user->privilege ?? 0),
                    'status' => $user->disabled ? 'disabled' : (string) ($user->status ?? 'active'),
                    'registered_at' => $user->synced_at ?? $user->updated_at,
                ];
            }
        }

        return $rows;
    }

    /**
     * Command counts for the selected device's own vendor. A Hikvision sync writes
     * to hikvision_device_commands, so counting only ZKTeco commands always read 0.
     *
     * @return array{pending: int, sent: int, acked: int, failed: int}
     */
    protected function commandCounts(): array
    {
        $vendor = $this->selectedVendor();
        $deviceId = $vendor === 'hikvision' ? $this->selectedHikvisionDeviceId() : null;

        if ($vendor === 'hikvision' && $deviceId !== null) {
            $counts = ['pending' => 0, 'sent' => 0, 'acked' => 0, 'failed' => 0];

            foreach (HikvisionDeviceCommand::query()->where('device_id', $deviceId)->get(['status']) as $command) {
                $status = strtolower((string) $command->status);
                if (array_key_exists($status, $counts)) {
                    $counts[$status]++;
                }
            }

            return $counts;
        }

        $query = ZktecoDeviceCommand::query()
            ->when($this->device_sn !== '', fn ($q) => $q->where('device_sn', $this->device_sn));

        return [
            'pending' => (clone $query)->where('status', 'pending')->count(),
            'sent' => (clone $query)->where('status', 'sent')->count(),
            'acked' => (clone $query)->where('status', 'acked')->count(),
            'failed' => (clone $query)->where('status', 'failed')->count(),
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    protected function recentCommandsForPendingUser()
    {
        if (! $this->pendingPin || $this->pendingDeviceSn === '') {
            return collect();
        }

        $device = $this->scopedDevices()
            ->where(function ($query): void {
                $query->where('device_sn', $this->pendingDeviceSn)
                    ->orWhere('device_identifier', $this->pendingDeviceSn);
            })
            ->first();

        if ($device !== null && $device->device_type === 'hikvision') {
            $hikvision = HikvisionDevice::query()->where('attendance_device_id', $device->id)->first();
            $deviceId = (string) ($hikvision?->device_id ?? $device->device_identifier);

            return HikvisionDeviceCommand::query()
                ->where('device_id', $deviceId)
                ->where('employee_no', (string) $this->pendingPin)
                ->latest()
                ->limit(10)
                ->get();
        }

        return ZktecoDeviceCommand::query()
            ->where('device_sn', $this->pendingDeviceSn)
            ->where('pin', $this->pendingPin)
            ->latest()
            ->limit(10)
            ->get();
    }

    protected function loadSectorOptions(): void
    {
        $erpApi = app(ErpApiClient::class);
        $erpSessionToken = app(ErpRequestTokenResolver::class)->resolve(request());
        $tokenKey = is_string($erpSessionToken) ? trim($erpSessionToken) : '';
        $cacheKey = $this->sectorOptionsCacheKey($tokenKey);

        if ($cacheKey !== null && is_array($cached = SafeCache::get($cacheKey))) {
            $this->sectorOptions = $cached;
            $this->sectorStatus = $this->sectorOptions === [] ? 'fetch_failed' : 'ok';

            return;
        }

        $this->sectorStatus = 'ok';

        if (! $erpApi->isEnabled()) {
            $this->sectorStatus = 'disabled';
            $this->sectorOptions = [];

            return;
        }

        $resolvedToken = is_string($erpSessionToken) && trim($erpSessionToken) !== ''
            ? trim($erpSessionToken)
            : null;

        $sectors = $erpApi->getApprovedSectorsWithTokenCached($resolvedToken);
        if ($sectors->isEmpty()) {
            $this->sectorStatus = 'fetch_failed';
            $this->sectorOptions = [];

            return;
        }

        $user = Auth::user();
        if ($user && ! $this->accessControl()->isPrivileged($user)) {
            $allowedIds = $this->accessControl()->managedSectorIds($user);
            $sectors = $sectors->filter(fn (array $sector) => in_array($sector['id'], $allowedIds, true))->values();
        }

        if ($sectors->isEmpty()) {
            $this->sectorStatus = 'fetch_failed';
            $this->sectorOptions = [];

            return;
        }

        $this->sectorOptions = $sectors->values()->all();

        if ($cacheKey !== null) {
            SafeCache::put($cacheKey, $this->sectorOptions, config('erp.cache_ttl'));
        }
    }

    protected function sectorOptionsCacheKey(string $tokenKey): ?string
    {
        $userId = Auth::id();
        $resolvedKey = $tokenKey !== '' ? $tokenKey : 'public';

        return 'register_user.sector_options.'.sha1($resolvedKey.':'.(string) $userId);
    }

    protected function forgetCachedSectorOptions(): void
    {
        $token = app(ErpRequestTokenResolver::class)->resolve(request());
        $tokenKey = is_string($token) ? trim($token) : '';
        $cacheKey = $this->sectorOptionsCacheKey($tokenKey);

        if ($cacheKey !== null) {
            SafeCache::forget($cacheKey);
        }
    }

    public function render()
    {
        $this->authorizePermission('zkteco.register.view');

        $erpApi = app(ErpApiClient::class);

        $rows = $this->registeredUserRows();
        $counts = $this->commandCounts();

        return view('livewire.zkteco.register-user-page', [
            'rows' => $rows,
            'rowTotal' => count($rows),
            'erpEnabled' => $erpApi->isEnabled(),
            'stats' => [
                'registered' => count($rows),
                'pending' => $counts['pending'],
                'sent' => $counts['sent'],
                'acked' => $counts['acked'],
            ],
            'recentCommands' => $this->recentCommandsForPendingUser(),
            'selectedVendor' => $this->selectedVendor(),
            'lastRefreshedAt' => now()->format('H:i:s'),
        ])->layout('layouts.app');
    }
}
