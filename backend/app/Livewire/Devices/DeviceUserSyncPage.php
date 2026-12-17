<?php

namespace App\Livewire\Devices;

use App\Jobs\SyncDeviceUsersJob;
use App\Jobs\SyncErpMasterDataJob;
use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceDevice;
use App\Models\DeviceUserSyncState;
use App\Models\ErpEmployee;
use App\Models\ErpSector;
use App\Models\HikvisionDeviceCommand;
use App\Services\Devices\Adapters\HikvisionUserSyncAdapter;
use App\Services\Devices\Adapters\ZktecoUserSyncAdapter;
use App\Services\Devices\BiometricTemplatePropagationService;
use App\Services\Devices\DeviceModelRegistryService;
use App\Services\Devices\DeviceUserChangeService;
use App\Services\Devices\DeviceUserSyncProgress;
use App\Services\Devices\DeviceUserSyncService;
use App\Services\Devices\DeviceUserSyncStatusService;
use App\Services\Devices\DeviceUserTemplateService;
use App\Services\Erp\ErpMasterSyncStatus;
use App\Services\Erp\SectorDisplayMap;
use App\Services\Hikvision\HikvisionDeviceDiagnosis;
use App\Services\Reports\ReportCsvExporter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/**
 * Device user sync — rebuilt around the real question: which ERP employees are
 * registered on which terminals.
 *
 * Layout mirrors that question: ERP employees and per-device rosters side by
 * side, then a per-employee per-device matrix as soon as anyone is selected,
 * then the bulk actions with one progress bar over the whole run.
 */
class DeviceUserSyncPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    private const PER_PAGE = 20;

    /** Largest face image a terminal will accept for an FDSetUp upload. */
    private const MAX_FACE_BYTES = 200 * 1024;

    public string $employee_search = '';

    public int $sector_id = 0;

    /** @var list<int> */
    public array $selectedEmployees = [];

    /** @var list<int> */
    public array $selectedDevices = [];

    public ?int $expandedDeviceId = null;

    public bool $confirmAll = false;

    public bool $confirmPurge = false;

    public bool $confirmErpSync = false;

    public bool $confirmLegacyNames = false;

    /**
     * Employee whose face is being captured from the operator's camera.
     *
     * The captured image is deliberately NOT held in a public property: a base64
     * JPEG in Livewire state would be re-serialised on every round trip.
     */
    public ?int $capturingEmployeeId = null;

    /**
     * Terminal whose model the capture is meant for.
     *
     * A face photo is only valid on the same device model, so the capture needs
     * an anchor. Null is resolved at capture time from the ticked device; when
     * that is ambiguous the operator must pick one before sending.
     */
    public ?int $faceCaptureDeviceId = null;

    /** @var list<array<string, mixed>> */
    public array $deviceDiagnoses = [];

    public string $statusMessage = '';

    public string $statusTone = 'info';

    public function mount(): void
    {
        $this->authorizePermission('attendance.devices.view');

        $employee = (int) request()->query('employee', 0);
        if ($employee > 0) {
            $this->selectedEmployees = [$employee];
        }

        $device = (int) request()->query('device', 0);
        if ($device > 0) {
            $this->selectedDevices = [$device];
            $this->expandedDeviceId = $device;
        }
    }

    public function updatedEmployeeSearch(): void
    {
        $this->resetPage();
    }

    public function updatedSectorId(): void
    {
        $this->resetPage();
    }

    public function toggleEmployee(int $employeeId): void
    {
        $this->selectedEmployees = $this->toggle($this->selectedEmployees, $employeeId);
    }

    public function toggleDevice(int $deviceId): void
    {
        $this->selectedDevices = $this->toggle($this->selectedDevices, $deviceId);
    }

    public function selectEmployeesOnPage(): void
    {
        $pageIds = $this->employeeQuery()->paginate(self::PER_PAGE)->pluck('erp_employee_id')
            ->map(fn ($id): int => (int) $id)->all();

        $this->selectedEmployees = array_values(array_unique([...$this->selectedEmployees, ...$pageIds]));
    }

    public function selectAllDevices(): void
    {
        $this->selectedDevices = $this->deviceQuery()->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    public function clearSelection(): void
    {
        $this->selectedEmployees = [];
        $this->selectedDevices = [];
        $this->statusMessage = '';
    }

    public function expandDevice(int $deviceId): void
    {
        $this->expandedDeviceId = $this->expandedDeviceId === $deviceId ? null : $deviceId;
    }

    public function startSync(): void
    {
        $this->authorizePermission('attendance.devices.view');

        if ($this->selectedEmployees === []) {
            $this->fail('Select at least one employee.');

            return;
        }

        $deviceIds = $this->selectedDevices !== []
            ? $this->selectedDevices
            : $this->deviceQuery()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($deviceIds === []) {
            $this->fail('No approved device in scope.');

            return;
        }

        $this->dispatchSync($this->selectedEmployees, $deviceIds, 'selected');
        $this->notify(sprintf(
            'Queued a sync of %d employee(s) across %d device(s). Watch the progress bar.',
            count($this->selectedEmployees),
            count($deviceIds),
        ));
    }

    public function armSyncAll(): void
    {
        $this->authorizePermission('attendance.devices.view');
        $this->confirmAll = true;
    }

    public function cancelSyncAll(): void
    {
        $this->confirmAll = false;
    }

    public function startSyncAll(): void
    {
        $this->authorizePermission('attendance.devices.view');

        $deviceIds = $this->deviceQuery()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $employeeIds = $this->employeeQuery()->pluck('erp_employee_id')->map(fn ($id): int => (int) $id)->all();

        if ($deviceIds === [] || $employeeIds === []) {
            $this->confirmAll = false;

            $this->fail('Nothing to sync: no approved device or no employee in scope.');

            return;
        }

        $this->confirmAll = false;
        // "Sync ALL employees → ALL devices" is an explicit re-push, so it forces
        // even users a terminal already holds. The armed confirm says exactly that.
        $this->dispatchSync($employeeIds, $deviceIds, 'all', true);
        $this->notify(sprintf(
            'Queued a full re-push of %d employee(s) across %d device(s).',
            count($employeeIds),
            count($deviceIds),
        ));
    }

    /**
     * Device-first sync: every active employee onto every device in scope.
     * Incremental, so terminals that already hold a user are counted as
     * "already in sync" instead of being re-pushed.
     */
    public function syncAllDevices(): void
    {
        $this->authorizePermission('attendance.devices.view');

        $employeeIds = $this->activeEmployeeIds();
        $deviceIds = $this->deviceQuery()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($employeeIds === [] || $deviceIds === []) {
            $this->fail('Nothing to sync: no active employee or no approved device in scope.');

            return;
        }

        $this->dispatchSync($employeeIds, $deviceIds, 'devices_all');
        $this->notify(sprintf(
            'Queued a sync of %d active employee(s) across all %d device(s). Watch the progress bar.',
            count($employeeIds),
            count($deviceIds),
        ));
    }

    /**
     * Device-first sync limited to the ticked devices.
     */
    public function syncSelectedDevices(): void
    {
        $this->authorizePermission('attendance.devices.view');

        $deviceIds = array_values(array_unique(array_filter(array_map('intval', $this->selectedDevices))));

        if ($deviceIds === []) {
            $this->fail('Select at least one device to sync.');

            return;
        }

        $employeeIds = $this->activeEmployeeIds();

        if ($employeeIds === []) {
            $this->fail('No active employee in scope.');

            return;
        }

        $this->dispatchSync($employeeIds, $deviceIds, 'devices_selected');
        $this->notify(sprintf(
            'Queued a sync of %d active employee(s) across %d selected device(s).',
            count($employeeIds),
            count($deviceIds),
        ));
    }

    /**
     * Pull the ERP approved directory and reconcile the local mirror, without
     * a shell. The sweep is what turns employees missing from HRM's approved
     * list into `terminated`; it does not delete from the terminals.
     */
    public function armErpSync(): void
    {
        $this->authorizePermission('attendance.devices.view');
        $this->confirmErpSync = true;
    }

    public function cancelErpSync(): void
    {
        $this->confirmErpSync = false;
    }

    public function runErpSync(): void
    {
        $this->authorizePermission('attendance.devices.view');
        $this->confirmErpSync = false;

        app(ErpMasterSyncStatus::class)->queued(auth()->id());
        SyncErpMasterDataJob::dispatch();

        $this->notify(
            'Queued the ERP directory sync. The counts under the buttons update when it finishes; '
            .'then use Purge inactive to remove the stale users from the terminals.'
        );
    }

    public function armPurgeInactive(): void
    {
        $this->authorizePermission('attendance.devices.view');
        $this->confirmPurge = true;
    }

    public function cancelPurgeInactive(): void
    {
        $this->confirmPurge = false;
    }

    /**
     * Remove device users that are no longer active in the ERP — the stale
     * employees left behind before the active-only scope existed.
     */
    public function purgeInactive(): void
    {
        $this->authorizePermission('attendance.devices.view');
        $this->confirmPurge = false;

        $deviceIds = $this->selectedDevices !== []
            ? array_values(array_unique(array_filter(array_map('intval', $this->selectedDevices))))
            : $this->deviceQuery()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $devices = $this->deviceQuery()->whereIn('id', $deviceIds)->orderBy('id')->get();

        if ($devices->isEmpty()) {
            $this->fail('No approved device in scope.');

            return;
        }

        $activeIds = $this->allActiveEmployeeIds();
        $active = array_fill_keys($activeIds, true);
        $statusService = app(DeviceUserSyncStatusService::class);
        $service = app(DeviceUserChangeService::class);

        $removed = 0;
        $updatedDevices = [];
        $pendingDevices = [];

        foreach ($devices as $device) {
            $employeeIds = [];
            foreach ($statusService->orphans($device, $activeIds) as $orphan) {
                $pin = (int) ($orphan['pin'] ?? 0);
                if ($pin > 0 && ! isset($active[$pin])) {
                    $employeeIds[] = $pin;
                }
            }

            if ($employeeIds === []) {
                continue;
            }

            $employeeIds = array_values(array_unique($employeeIds));
            $report = $service->apply($employeeIds, 'delete', 'manual_purge', [(int) $device->id]);
            $removed += count($employeeIds);

            if (($report['summary']['pending'] ?? 0) > 0) {
                $pendingDevices[] = $device->deviceLabel();
            } else {
                $updatedDevices[] = $device->deviceLabel();
            }
        }

        if ($removed === 0) {
            $this->notify('No inactive device user found — every roster user is an active employee.');

            return;
        }

        $message = sprintf('Queued %d inactive user(s) for removal.', $removed);
        if ($updatedDevices !== []) {
            $message .= ' Updated: '.implode(', ', $updatedDevices).'.';
        }
        if ($pendingDevices !== []) {
            $message .= ' Pending (device offline, retried by cron): '.implode(', ', $pendingDevices).'.';
        }

        $this->notify($message, $pendingDevices === [] ? 'success' : 'warning');
    }

    public function retryFailed(): void
    {
        $this->authorizePermission('attendance.devices.view');

        $failedPairs = DeviceUserSyncState::query()
            ->where('last_status', 'failed')
            ->get(['employee_id', 'attendance_device_id']);

        if ($failedPairs->isEmpty()) {
            $this->notify('No failed pairs to retry.');

            return;
        }

        // Retry each pair on its own device. Passing the distinct employee list
        // and the distinct device list re-pushes every employee to every device,
        // which multiplies work instead of narrowing it.
        foreach ($failedPairs->groupBy('attendance_device_id') as $deviceId => $pairs) {
            $employeeIds = $pairs->pluck('employee_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();

            if ($employeeIds === [] || (int) $deviceId <= 0) {
                continue;
            }

            $this->dispatchSync($employeeIds, [(int) $deviceId], 'retry', true);
        }

        $this->notify(sprintf('Retrying %d failed pair(s).', $failedPairs->count()));
    }

    /**
     * The Hikvision doctor's checks, surfaced where the operator already is:
     * registry link (and its repair), approval gate, roster, command outbox and
     * the last events, each with what to do next.
     */
    public function diagnoseSelectedDevices(HikvisionDeviceDiagnosis $diagnosis): void
    {
        $this->authorizePermission('attendance.devices.view');

        $ids = array_values(array_unique(array_filter(array_map('intval', $this->selectedDevices))));

        if ($ids === []) {
            $this->deviceDiagnoses = [];
            $this->fail('Select at least one device to diagnose.');

            return;
        }

        $devices = $this->deviceQuery()->whereIn('id', $ids)->get();

        $this->deviceDiagnoses = [];
        $healed = 0;
        $blocked = 0;

        foreach ($devices as $device) {
            if ($device->device_type !== 'hikvision') {
                $this->deviceDiagnoses[] = [
                    'device_id' => (string) ($device->device_identifier ?? $device->device_sn ?? ''),
                    'link' => 'not_hikvision',
                    'approved' => true,
                    'roster' => 0,
                    'outbox' => [],
                    'events' => [],
                    'verdict' => 'Not a Hikvision terminal',
                    'action' => 'ZKTeco devices are diagnosed on the ZKTeco ADMS page; this check covers Hikvision links, rosters and commands.',
                ];

                continue;
            }

            $report = $diagnosis->forAttendanceDevice($device, 5);
            $this->deviceDiagnoses[] = $report;

            $healed += ($report['link'] ?? '') === 'healed' ? 1 : 0;
            $blocked += ($report['approved'] ?? false) ? 0 : 1;
        }

        $this->notify(sprintf(
            'Diagnosed %d device(s): %d link(s) healed, %d need attention.',
            count($this->deviceDiagnoses),
            $healed,
            $blocked,
        ), $blocked > 0 ? 'warning' : 'success');
    }

    public function clearDiagnoses(): void
    {
        $this->deviceDiagnoses = [];
    }

    public function harvestBiometrics(): void
    {
        $this->authorizePermission('attendance.devices.view');

        $deviceIds = $this->selectedDevices !== []
            ? $this->selectedDevices
            : $this->deviceQuery()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($deviceIds === []) {
            $this->fail('Select at least one device first.');

            return;
        }

        $employeeId = count($this->selectedEmployees) === 1 ? (int) $this->selectedEmployees[0] : null;
        $result = app(DeviceUserSyncService::class)->harvestBiometrics($deviceIds, $employeeId);

        // This counts commands queued, not templates captured: the device answers
        // later. Say so explicitly, and point at where the real answer appears,
        // so a harvest that captures nothing cannot look like success.
        $this->notify(sprintf(
            'Asked %d device(s) for their biometric templates (%d failed). '
            .'The number captured appears after the next poll — check the roster row for a face template, '
            .'or Hikvision Diagnostics for a "face harvest: …" result.',
            $result['queried'],
            $result['failed'],
        ));
    }

    public function verifyOnDevices(): void
    {
        $this->authorizePermission('attendance.devices.view');

        $deviceIds = $this->selectedDevices !== []
            ? $this->selectedDevices
            : $this->deviceQuery()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($deviceIds === []) {
            $this->fail('Select at least one device first.');

            return;
        }

        $result = app(DeviceUserSyncService::class)->verifyOnDevices($deviceIds);
        $this->notify(sprintf(
            'Requested the user list from %d device(s) (%d failed). The roster refreshes after they poll.',
            $result['queried'],
            $result['failed'],
        ));
    }

    public function rebuildRoster(): void
    {
        $this->authorizePermission('attendance.devices.view');

        $deviceIds = $this->selectedDevices !== []
            ? $this->selectedDevices
            : $this->deviceQuery()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($deviceIds === []) {
            $this->fail('Select at least one device first.');

            return;
        }

        $result = app(DeviceUserSyncService::class)->rebuildRoster($deviceIds);
        $this->notify(sprintf(
            'Requested the full user list from %d device(s) (%d failed). Nothing was deleted on the terminals; the rosters refresh as they poll.',
            $result['queued'],
            $result['failed'],
        ));
    }

    public function armLegacyNames(): void
    {
        $this->authorizePermission('attendance.devices.view');
        $this->confirmLegacyNames = true;
    }

    public function cancelLegacyNames(): void
    {
        $this->confirmLegacyNames = false;
    }

    public function requeueLegacyNames(): void
    {
        $this->authorizePermission('attendance.devices.view');
        $this->confirmLegacyNames = false;

        $deviceIds = $this->selectedDevices !== []
            ? $this->selectedDevices
            : $this->deviceQuery()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($deviceIds === []) {
            $this->fail('Select at least one device first.');

            return;
        }

        $result = app(DeviceUserSyncService::class)->requeueLegacyNames($deviceIds);
        $this->notify(sprintf(
            'Queued a name re-push for %d legacy-format row(s); %d left alone (already current or no ERP match).',
            $result['queued'],
            $result['skipped'],
        ));
    }

    public function startFaceCapture(int $employeeId): void
    {
        $this->authorizePermission('attendance.devices.view');

        if (! $this->activeEmployeeQuery()->where('erp_employee_id', $employeeId)->exists()) {
            $this->fail('That employee is not in scope.');

            return;
        }

        $this->capturingEmployeeId = $employeeId;

        // Pre-select the anchor when the choice is unambiguous; leave it null so
        // the operator is asked when it is not.
        $candidates = $this->approvedHikvisionDevices();
        $this->faceCaptureDeviceId = $candidates->count() === 1 ? (int) $candidates->first()->id : null;
    }

    public function cancelFaceCapture(): void
    {
        $this->capturingEmployeeId = null;
        $this->faceCaptureDeviceId = null;
    }

    /**
     * Store a face captured on the operator's PC and push it to Hikvision.
     *
     * The image comes from a canvas in the browser, so nothing about it can be
     * trusted: the type, the magic bytes and the size are all re-checked here.
     * A JPEG can only be written to a Hikvision terminal — the ZKTeco encoding is
     * a different, device-bound template — so a run with no Hikvision target is
     * refused rather than half-applied.
     */
    public function saveCapturedFace(int $employeeId, string $dataUrl, ?int $deviceId = null, bool $allPeers = true): void
    {
        $this->authorizePermission('attendance.devices.view');
        $this->capturingEmployeeId = null;

        // The dialog chooses the terminal in the browser (no round-trip while the
        // camera is live), so the choice arrives here and is still validated
        // against the in-scope devices — a forged id cannot reach another model.
        if ($deviceId !== null) {
            $this->faceCaptureDeviceId = $deviceId;
        }

        if (! $this->activeEmployeeQuery()->where('erp_employee_id', $employeeId)->exists()) {
            $this->fail('That employee is not in scope.');

            return;
        }

        $prefix = 'data:image/jpeg;base64,';
        if (! str_starts_with($dataUrl, $prefix)) {
            $this->fail('Only a JPEG capture can be sent to a Hikvision terminal.');

            return;
        }

        $base64 = substr($dataUrl, strlen($prefix));
        $binary = base64_decode($base64, true);

        if ($binary === false || $binary === '') {
            $this->fail('The capture could not be read. Please take the photo again.');

            return;
        }

        if (substr($binary, 0, 3) !== "\xFF\xD8\xFF") {
            $this->fail('That is not a JPEG image.');

            return;
        }

        if (strlen($binary) > self::MAX_FACE_BYTES) {
            $this->fail(sprintf(
                'The capture is %d KB; a terminal accepts up to %d KB. Move closer and retake.',
                (int) ceil(strlen($binary) / 1024),
                (int) (self::MAX_FACE_BYTES / 1024),
            ));

            return;
        }

        $anchor = $this->faceCaptureAnchor();
        if ($anchor === null) {
            $this->fail('Choose the terminal this face is for. A face photo is only valid on the same device model.');

            return;
        }

        $anchorModel = app(BiometricTemplatePropagationService::class)->modelOfDevice($anchor);
        $targets = $this->faceCaptureTargets($anchor, $allPeers);
        if ($targets === []) {
            $this->fail('No approved Hikvision terminal is in scope. A face photo cannot be sent to a ZKTeco terminal.');

            return;
        }

        try {
            app(DeviceUserTemplateService::class)->store($employeeId, 'hikvision', 'face', $base64, 'jpeg', 0, (int) $anchor->id);
            $result = app(DeviceUserSyncService::class)->syncEmployee($employeeId, array_column($targets, 'id'));
        } catch (Throwable $e) {
            Log::error('device_sync.face_capture_failed', [
                'employee_id' => $employeeId,
                'anchor_device_id' => $anchor->id,
                'error' => $e->getMessage(),
            ]);
            $this->fail('The face was captured but the push failed. Check the device diagnostics.');

            return;
        }

        $anchorName = (string) ($anchor->device_name ?: $anchor->device_identifier);

        if (! $allPeers) {
            $this->notify(sprintf(
                'Face captured and queued on %s only, %d failed. Verify the person actually unlocks that terminal — an accepted upload is not proof the face matches.',
                $anchorName,
                $result['failed'],
            ));

            return;
        }

        // A partial push must never read as success: name the terminals that
        // were left out because their model cannot load this face.
        $skipped = $this->faceCaptureSkipped($anchor);
        $skippedNote = $skipped === []
            ? ''
            : sprintf(
                ' Skipped %d terminal(s) of another %s: %s.',
                count($skipped),
                $anchorModel === null ? 'or unknown model' : 'model',
                implode(', ', $skipped)
            );

        $this->notify(sprintf(
            'Face captured and queued on %d terminal(s) of model %s, %d failed.%s%s Verify the person actually unlocks a terminal — an accepted upload is not proof the face matches.',
            $result['queued'],
            $anchorModel ?? 'unknown',
            $result['failed'],
            $skippedNote,
            $anchorModel === null
                ? ' This terminal reports no model, so no peer terminal was included; set its model to reach same-model peers.'
                : ''
        ));
    }

    /**
     * Approved Hikvision terminals the operator may target.
     *
     * Ticked devices narrow the list; nothing ticked means every approved
     * Hikvision terminal. ZKTeco is excluded structurally, not by a check.
     *
     * @return Collection<int, AttendanceDevice>
     */
    private function approvedHikvisionDevices(): Collection
    {
        $query = AttendanceDevice::query()
            ->where('status', 'approved')
            ->where('device_type', 'hikvision');

        if ($this->selectedDevices !== []) {
            $query->whereIn('id', array_map('intval', $this->selectedDevices));
        }

        return $query->orderBy('device_name')->get();
    }

    /*
    |--------------------------------------------------------------------
    | Model registration — the manual fallback when a terminal never
    | answers a device-info query. Vendor-scoped throughout: a Hikvision
    | model can never be applied to a ZKTeco terminal, because biometric
    | fan-out groups by model and the two vendors' templates differ.
    |--------------------------------------------------------------------
    */

    public bool $modelDialogOpen = false;

    /** @var array<int, int> */
    public array $modelDialogDeviceIds = [];

    public ?int $modelDialogModelId = null;

    public string $modelDialogVendor = 'hikvision';

    public bool $newModelDialogOpen = false;

    public string $newModelName = '';

    public string $newModelNotes = '';

    /**
     * Open the registration dialog. Passing a device preselects it; otherwise
     * the operator's ticked devices are the starting selection.
     */
    public function openModelRegistration(?int $deviceId = null): void
    {
        $this->authorizePermission('attendance.devices.manage_model');

        $preselect = [];
        if ($deviceId !== null) {
            $preselect = [(int) $deviceId];
        } elseif ($this->selectedDevices !== []) {
            $preselect = array_map('intval', $this->selectedDevices);
        }

        $preselect = array_values(array_filter($preselect));
        $first = $preselect !== []
            ? $this->deviceQuery()->whereKey($preselect[0])->first()
            : null;

        $vendor = $first instanceof AttendanceDevice
            ? strtolower((string) $first->device_type)
            : 'hikvision';

        $this->modelDialogVendor = in_array($vendor, DeviceModelRegistryService::VENDORS, true)
            ? $vendor
            : 'hikvision';
        $this->modelDialogDeviceIds = $preselect;
        $this->modelDialogModelId = null;
        $this->newModelDialogOpen = false;
        $this->modelDialogOpen = true;
    }

    public function closeModelRegistration(): void
    {
        $this->modelDialogOpen = false;
        $this->newModelDialogOpen = false;
    }

    public function openNewModelDialog(): void
    {
        $this->authorizePermission('attendance.devices.manage_model');

        $this->newModelName = '';
        $this->newModelNotes = '';
        $this->newModelDialogOpen = true;
    }

    public function closeNewModelDialog(): void
    {
        $this->newModelDialogOpen = false;
    }

    /**
     * Register a catalogue entry. Idempotent on the normalised key, so the same
     * model entered again selects the existing row instead of splitting a group.
     */
    public function registerModel(): void
    {
        $this->authorizePermission('attendance.devices.manage_model');

        try {
            $model = app(DeviceModelRegistryService::class)->register(
                $this->modelDialogVendor,
                $this->newModelName,
                $this->newModelNotes !== '' ? $this->newModelNotes : null,
                auth()->id(),
            );
        } catch (InvalidArgumentException $e) {
            $this->fail($e->getMessage());

            return;
        }

        $this->modelDialogModelId = (int) $model->id;
        $this->newModelDialogOpen = false;
        $this->newModelName = '';
        $this->newModelNotes = '';

        $this->notify(sprintf(
            '%s is in the %s catalogue and selected. Submit to apply it to the chosen terminals.',
            $model->name,
            $model->vendor,
        ));
    }

    public function assignModelToDevices(): void
    {
        $this->authorizePermission('attendance.devices.manage_model');

        if ($this->modelDialogDeviceIds === [] || $this->modelDialogModelId === null) {
            $this->fail('Choose at least one terminal and one model.');

            return;
        }

        // Only devices this page may show can be registered.
        $allowed = $this->deviceQuery()
            ->whereKey(array_map('intval', $this->modelDialogDeviceIds))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        try {
            $outcomes = app(DeviceModelRegistryService::class)->assign(
                $allowed,
                (int) $this->modelDialogModelId,
                auth()->id(),
            );
        } catch (InvalidArgumentException $e) {
            $this->fail($e->getMessage());

            return;
        }

        $this->modelDialogOpen = false;

        $parts = [sprintf('%d terminal(s) updated', $outcomes['updated'])];
        if ($outcomes['unchanged'] > 0) {
            $parts[] = sprintf('%d already had that model', $outcomes['unchanged']);
        }
        if ($outcomes['wrong_vendor'] > 0) {
            $parts[] = sprintf(
                '%d skipped for another vendor (%s)',
                $outcomes['wrong_vendor'],
                implode(', ', $outcomes['wrong_vendor_names']),
            );
        }
        if ($outcomes['missing'] > 0) {
            $parts[] = sprintf('%d could not be found', $outcomes['missing']);
        }

        $this->notify(
            'Model registration: '.implode(', ', $parts).
            '. Reopen Capture face to see the new same-model peers.'
        );
    }

    /**
     * The terminal whose model the capture is for.
     *
     * The operator's explicit pick wins; otherwise a single in-scope terminal is
     * unambiguous. More than one candidate is not guessed at — a wrong guess
     * silently writes a face the terminal cannot load.
     */
    private function faceCaptureAnchor(): ?AttendanceDevice
    {
        $candidates = $this->approvedHikvisionDevices();

        if ($this->faceCaptureDeviceId !== null) {
            $picked = $candidates->firstWhere('id', (int) $this->faceCaptureDeviceId);

            return $picked instanceof AttendanceDevice ? $picked : null;
        }

        return $candidates->count() === 1 && $candidates->first() instanceof AttendanceDevice
            ? $candidates->first()
            : null;
    }

    /**
     * Terminals this capture may reach: only those of the anchor's model.
     *
     * `faceCaptureTargets()` used to return every approved Hikvision terminal,
     * so a JPEG captured for one model was pushed to all of them — the exact
     * failure the same-vendor/same-model capability note warns about.
     *
     * @return list<array{id: int, name: string}>
     */
    private function faceCaptureTargets(AttendanceDevice $anchor, bool $allPeers = true): array
    {
        $rules = app(BiometricTemplatePropagationService::class);
        $anchorModel = $rules->modelOfDevice($anchor);

        $self = [[
            'id' => (int) $anchor->id,
            'name' => (string) ($anchor->device_name ?: $anchor->device_identifier),
        ]];

        // "This terminal only" is an explicit operator choice, so honour it
        // regardless of the model.
        if (! $allPeers) {
            return $self;
        }

        // An unknown model cannot prove same-model compatibility, but it must not
        // block the capture either: the operator explicitly chose this terminal,
        // so sending exactly there is a single deliberate target, not a fan-out.
        // Peers stay excluded — an unknown model is not evidence of compatibility.
        // (Production: the Hikvision terminals report no model at all, which made
        // a strict rule refuse every capture with "no terminal in scope".)
        if ($anchorModel === null) {
            return $self;
        }

        return $this->approvedHikvisionDevices()
            ->filter(fn (AttendanceDevice $device): bool => $rules->modelOfDevice($device) === $anchorModel)
            ->map(fn (AttendanceDevice $device): array => [
                'id' => (int) $device->id,
                'name' => (string) ($device->device_name ?: $device->device_identifier),
            ])
            ->values()
            ->all();
    }

    /**
     * In-scope terminals excluded by the model rule, by name.
     *
     * @return list<string>
     */
    private function faceCaptureSkipped(AttendanceDevice $anchor): array
    {
        $rules = app(BiometricTemplatePropagationService::class);
        $anchorModel = $rules->modelOfDevice($anchor);

        return $this->approvedHikvisionDevices()
            ->filter(fn (AttendanceDevice $device): bool => $rules->modelOfDevice($device) !== $anchorModel)
            ->map(fn (AttendanceDevice $device): string => (string) ($device->device_name ?: $device->device_identifier))
            ->values()
            ->all();
    }

    /**
     * What the capture dialog shows before the operator sends anything.
     *
     * Each candidate carries its own reach, so changing the selector updates the
     * preview in the browser: this dialog must never make a Livewire round-trip
     * while the camera is live.
     *
     * @return array{anchor_id: int|null, anchor_model: string|null, anchor_name: string|null, candidates: list<array<string, mixed>>, target_count: int, target_names: list<string>, skipped_names: list<string>}
     */
    private function faceCapturePreview(): array
    {
        $rules = app(BiometricTemplatePropagationService::class);
        $candidates = $this->approvedHikvisionDevices();
        $anchor = $this->faceCaptureAnchor();

        $options = $candidates->map(function (AttendanceDevice $device) use ($rules, $candidates): array {
            $model = $rules->modelOfDevice($device);
            $targets = $model === null
                ? [(string) ($device->device_name ?: $device->device_identifier)]
                : $candidates
                    ->filter(fn (AttendanceDevice $peer): bool => $rules->modelOfDevice($peer) === $model)
                    ->map(fn (AttendanceDevice $peer): string => (string) ($peer->device_name ?: $peer->device_identifier))
                    ->values()
                    ->all();

            $name = (string) ($device->device_name ?: $device->device_identifier);

            return [
                'id' => (int) $device->id,
                'name' => $name,
                'self_name' => $name,
                'model' => $model ?? 'model unknown',
                'model_known' => $model !== null,
                'target_count' => count($targets),
                'target_names' => $targets,
                'skipped_names' => $model === null
                    ? $candidates
                        ->reject(fn (AttendanceDevice $peer): bool => (int) $peer->id === (int) $device->id)
                        ->map(fn (AttendanceDevice $peer): string => (string) ($peer->device_name ?: $peer->device_identifier))
                        ->values()
                        ->all()
                    : $candidates
                        ->filter(fn (AttendanceDevice $peer): bool => $rules->modelOfDevice($peer) !== $model)
                        ->map(fn (AttendanceDevice $peer): string => (string) ($peer->device_name ?: $peer->device_identifier))
                        ->values()
                        ->all(),
            ];
        })->values()->all();

        $targets = $anchor !== null ? $this->faceCaptureTargets($anchor) : [];

        return [
            'anchor_id' => $anchor !== null ? (int) $anchor->id : null,
            'anchor_model' => $anchor !== null ? $rules->modelOfDevice($anchor) : null,
            'anchor_name' => $anchor !== null ? (string) ($anchor->device_name ?: $anchor->device_identifier) : null,
            'candidates' => $options,
            'target_count' => count($targets),
            'target_names' => array_column($targets, 'name'),
            'skipped_names' => $anchor !== null ? $this->faceCaptureSkipped($anchor) : [],
        ];
    }

    public function removeOrphan(int $deviceId, string $pin): void
    {
        $this->authorizePermission('attendance.devices.view');

        $device = $this->deviceQuery()->whereKey($deviceId)->first();
        if ($device === null) {
            $this->fail('Device not found in scope.');

            return;
        }

        $adapter = match ($device->device_type) {
            'zkteco' => app(ZktecoUserSyncAdapter::class),
            'hikvision' => app(HikvisionUserSyncAdapter::class),
            default => null,
        };

        if ($adapter === null || ! $adapter->delete($device, (int) $pin)) {
            $this->fail('Could not queue the delete for that user.');

            return;
        }

        $this->notify('Queued the removal of user '.$pin.' from '.$device->deviceLabel().'.');
    }

    public function refreshProgress(): void
    {
        // The render pass reads the progress snapshot; this method exists so
        // wire:poll has a target and the component re-renders.
    }

    public function exportCsv()
    {
        $this->authorizePermission('attendance.devices.view');

        $statusService = app(DeviceUserSyncStatusService::class);
        $employeeIds = $this->selectedEmployees !== []
            ? $this->selectedEmployees
            : $this->employeeQuery()->pluck('erp_employee_id')->map(fn ($id): int => (int) $id)->all();

        $devices = $this->deviceQuery()->orderBy('id')->get();
        $matrix = $statusService->matrix($employeeIds, $devices);

        $rows = collect($matrix)->map(fn (array $row) => [
            $row['employee_id'],
            $row['name'],
            $row['rollup_label'],
            $row['synced_devices'].'/'.$row['total_devices'],
            collect($row['devices'])
                ->map(fn (array $device) => $device['device_name'].': '.$device['rollup_label'])
                ->implode(' | '),
        ]);

        return app(ReportCsvExporter::class)->download(
            'device-user-sync-'.now()->format('Ymd-His').'.csv',
            ['Employee ID', 'Employee', 'Overall', 'Devices synced', 'Per device'],
            $rows,
        );
    }

    public function render()
    {
        $this->authorizePermission('attendance.devices.view');

        $statusService = app(DeviceUserSyncStatusService::class);
        $progress = app(DeviceUserSyncProgress::class)->snapshot();

        $employees = $this->employeeQuery()
            ->orderBy('name')
            ->paginate(self::PER_PAGE);

        $devices = $this->deviceQuery()->orderBy('sector_id')->orderBy('device_type')->orderBy('id')->get();
        $erpIds = $this->allActiveEmployeeIds();

        $rosters = [];
        if ($this->expandedDeviceId !== null) {
            $expanded = $devices->firstWhere('id', $this->expandedDeviceId);
            if ($expanded !== null) {
                $rosters[$expanded->id] = [
                    'roster' => $statusService->deviceRoster($expanded, $erpIds),
                    'orphans' => $statusService->orphans($expanded, $erpIds),
                ];
            }
        }

        $rosterCounts = $devices->mapWithKeys(fn (AttendanceDevice $device) => [
            $device->id => count($statusService->deviceRoster($device)),
        ])->all();

        // What we mirror, plus the largest roster ever observed. Deliberately not
        // compared: the high-water mark is a lower bound, not the device's size.
        $observations = $devices->mapWithKeys(fn (AttendanceDevice $device) => [
            $device->id => $statusService->rosterObservation($device, $rosterCounts[$device->id] ?? 0),
        ])->all();

        $matrix = $this->selectedEmployees !== []
            ? $statusService->matrix($this->selectedEmployees, $devices)
            : [];

        // Only built when something is selected: with no selection this must not
        // touch the 617-employee roster at all.
        $biometricPanel = $this->selectedEmployees !== []
            ? $statusService->biometricPanel(
                array_map('intval', $this->selectedEmployees),
                $this->selectedDevices !== []
                    ? $devices->whereIn('id', array_map('intval', $this->selectedDevices))
                    : $devices
            )
            : [];

        $sectors = ErpSector::query()->orderBy('name')->get(['id', 'name']);

        // Each device row shows what it is posted to, resolved from the local
        // sector mirror (same map the Attendance Devices page uses).
        $sectorLabels = app(SectorDisplayMap::class)->labels(
            $sectors->map(fn ($sector) => ['id' => (int) $sector->id, 'name' => (string) $sector->name])->all(),
            $devices->pluck('sector_id')->filter()->all()
        );

        // Only built while the dialog is open. Deliberately scoped to the
        // dialog's vendor: a Hikvision model must never be offered for a ZKTeco
        // terminal, and the flat device list makes that obvious.
        $modelRegistry = null;
        if ($this->modelDialogOpen) {
            $registry = app(DeviceModelRegistryService::class);

            $dialogDevices = $this->deviceQuery()
                ->where('device_type', $this->modelDialogVendor)
                ->orderBy('device_name')
                ->get();

            // Why auto-detection did not work, per terminal: the last
            // device_info command state, shown beside the model.
            $deviceInfoStates = HikvisionDeviceCommand::query()
                ->whereIn('device_id', $dialogDevices
                    ->map(fn (AttendanceDevice $device): string => (string) ($device->device_sn ?: $device->device_identifier))
                    ->all())
                ->where('command_type', 'device_info')
                ->orderByDesc('id')
                ->get()
                ->unique('device_id')
                ->keyBy('device_id');

            $modelRegistry = [
                'vendor' => $this->modelDialogVendor,
                'models' => $registry->catalogue($this->modelDialogVendor)
                    ->map(fn ($model): array => ['id' => (int) $model->id, 'name' => (string) $model->name])
                    ->all(),
                'selected' => array_map('intval', $this->modelDialogDeviceIds),
                'devices' => $dialogDevices->map(function (AttendanceDevice $device) use ($deviceInfoStates): array {
                    $serial = (string) ($device->device_sn ?: $device->device_identifier);
                    $command = $deviceInfoStates->get($serial);
                    $model = trim((string) $device->model);

                    return [
                        'id' => (int) $device->id,
                        'name' => (string) ($device->device_name ?: $device->device_identifier),
                        'model' => $model !== '' ? $model : null,
                        'source' => $device->model_source,
                        'device_info' => $command?->status,
                    ];
                })->all(),
            ];
        }

        return view('livewire.devices.device-user-sync-page', [
            'employees' => $employees,
            'devices' => $devices,
            'sectors' => $sectors,
            'sectorLabels' => $sectorLabels,
            'rosterCounts' => $rosterCounts,
            'observations' => $observations,
            'rosters' => $rosters,
            'matrix' => $matrix,
            'biometricPanel' => $biometricPanel,
            'modelRegistry' => $modelRegistry,
            'canManageModels' => (bool) (auth()->user()?->is_super_admin
                || auth()->user()?->can('attendance.devices.manage_model')),
            'faceCapture' => $this->capturingEmployeeId !== null ? $this->faceCapturePreview() : null,
            'progress' => $progress,
            'kpis' => $statusService->kpis($devices),
            'capabilities' => app(DeviceUserSyncService::class)->capabilities(),
            'erpSyncLine' => app(ErpMasterSyncStatus::class)->line(),
            'canSync' => $this->canPermission('attendance.devices.view'),
        ])->layout('layouts.app', ['title' => 'Device User Sync']);
    }

    /**
     * @param  list<int>  $employeeIds
     * @param  list<int>  $deviceIds
     */
    private function dispatchSync(array $employeeIds, array $deviceIds, string $mode, bool $force = false): void
    {
        // Record the run before handing it to the queue: until the worker picks
        // it up the page reads "Queued — waiting for a worker" instead of idle,
        // which is how a queue that nobody consumes used to look like nothing
        // happening at all.
        app(DeviceUserSyncProgress::class)->start(count($employeeIds), count($deviceIds), $mode);

        SyncDeviceUsersJob::dispatch($employeeIds, $deviceIds, ['mode' => $mode, 'force' => $force]);
    }

    /**
     * @param  list<int>  $list
     * @return list<int>
     */
    private function toggle(array $list, int $id): array
    {
        return in_array($id, $list, true)
            ? array_values(array_diff($list, [$id]))
            : [...$list, $id];
    }

    private function notify(string $message, string $tone = 'success'): void
    {
        $this->statusMessage = $message;
        $this->statusTone = $tone;
        $this->dispatch('toast', type: $tone, message: $message);
    }

    private function fail(string $message): void
    {
        $this->notify($message, 'warning');
    }

    /**
     * Active employees inside the caller's sector scope, ignoring the search
     * box — the device-first actions act on the whole active roster.
     */
    private function activeEmployeeQuery()
    {
        $query = $this->accessControl()->applySectorScope(ErpEmployee::query()->active());

        if ($this->sector_id > 0) {
            $query->where('sector_id', $this->sector_id);
        }

        return $query;
    }

    /**
     * Every active employee, ignoring the page's sector and search filters.
     * Purge and the roster's "in ERP" marker must never be driven by a filter:
     * acting on a filtered view would remove employees that are merely out of
     * view, not out of the ERP.
     *
     * @return list<int>
     */
    private function allActiveEmployeeIds(): array
    {
        return ErpEmployee::query()
            ->active()
            ->pluck('erp_employee_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @return list<int>
     */
    private function activeEmployeeIds(): array
    {
        return $this->activeEmployeeQuery()
            ->pluck('erp_employee_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private function employeeQuery()
    {
        $query = $this->activeEmployeeQuery();

        $search = trim($this->employee_search);
        if ($search !== '') {
            if (ctype_digit($search)) {
                $id = (int) $search;
                $query->where(function ($builder) use ($id): void {
                    // emp_id is stored as "emp-233", so the bare number typed in
                    // the search box has to match that shape too.
                    $builder->where('erp_employee_id', $id)
                        ->orWhere('emp_id', (string) $id)
                        ->orWhere('emp_id', 'emp-'.$id)
                        ->orWhere('pin', (string) $id);
                });
            } else {
                $query->where('name', 'like', '%'.$search.'%');
            }
        }

        return $query;
    }

    /**
     * @return Builder<AttendanceDevice>
     */
    private function deviceQuery()
    {
        return $this->accessControl()->applySectorScope(
            AttendanceDevice::query()->approved()->syncable()
        );
    }
}
