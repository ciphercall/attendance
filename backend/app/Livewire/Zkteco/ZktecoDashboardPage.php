<?php

namespace App\Livewire\Zkteco;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceDevice;
use App\Models\ZktecoDeviceUser;
use App\Models\ZktecoRawLog;
use App\Services\ZKTeco\DeviceCommandQueue;
use App\Services\ZKTeco\ZktecoDashboardService;
use App\Services\ZKTeco\ZktecoDatabaseMaintenanceService;
use App\Services\ZKTeco\ZktecoPruneProcess;
use App\Services\ZKTeco\ZktecoPruneProgress;
use Illuminate\Support\Carbon;
use Livewire\Component;
use Livewire\WithPagination;

class ZktecoDashboardPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public string $tab = 'events';

    public string $deviceFilter = '';

    public string $syncDeviceSn = '';

    public string $rawMethod = '';

    public string $rawEndpoint = '';

    public int $timelineHours = 24;

    public string $syncStatusMessage = '';

    public ?string $lastUserImportLabel = null;

    public ?int $editingUserId = null;

    public string $editingName = '';

    public string $editingStatus = 'active';

    public string $editingCardNo = '';

    public int $editingGroupId = 1;

    public bool $maintenancePanelOpen = false;

    public int $purgeDays = 30;

    /** @var array<string, mixed>|null */
    public ?array $maintenancePreview = null;

    public bool $maintenanceRunning = false;

    public bool $showMaintenanceConfirm = false;

    public string $maintenanceMode = '';

    public bool $maintenanceAcknowledged = false;

    /** @var array<string, mixed>|null */
    public ?array $maintenanceResult = null;

    public function mount(): void
    {
        $this->purgeDays = (int) config('zkteco.retention.default_purge_days', 30);
    }

    public function refreshNow(): void
    {
        $this->lastUserImportLabel = null;
        $this->resetPage();
    }

    public function syncUsers(): void
    {
        $this->authorizePermission('zkteco.dashboard.view');
        $sn = $this->syncDeviceSn !== '' ? $this->syncDeviceSn : $this->deviceFilter;
        if ($sn === '') {
            $this->syncStatusMessage = 'Select a device before queueing sync.';

            return;
        }

        $device = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->where('status', 'approved')
            ->where(function ($query) use ($sn) {
                $query->where('device_sn', $sn)->orWhere('device_identifier', $sn);
            })
            ->first();

        if (! $device) {
            $this->syncStatusMessage = 'Sync requires an approved device. Approve it under Attendance Devices first.';
            session()->flash('error', $this->syncStatusMessage);

            return;
        }

        $queued = app(DeviceCommandQueue::class)->forceQueueUsersQuery($device->device_sn);
        $this->tab = 'users';
        $this->deviceFilter = $sn;
        $this->resetPage();
        $lastImport = app(ZktecoDashboardService::class)->lastUserImportAt($device->device_sn);
        $this->lastUserImportLabel = $lastImport?->diffForHumans();
        $this->syncStatusMessage = $queued
            ? 'Sync queued — users will appear after the device responds (usually within seconds if online).'
            : 'Sync could not be queued. Try again in a moment.';
        session()->flash('status', $this->syncStatusMessage);
    }

    public function editUser(int $id): void
    {
        $this->authorizePermission('zkteco.register.view');
        $user = ZktecoDeviceUser::query()->withTrashed()->find($id);
        if (! $user || $user->trashed()) {
            session()->flash('error', 'User not found or already removed.');

            return;
        }
        $this->editingUserId = $user->id;
        $this->editingName = (string) $user->name;
        $this->editingStatus = (string) ($user->status ?? 'active');
        $this->editingCardNo = (string) ($user->card_no ?? '');
        $this->editingGroupId = (int) ($user->group_id ?: 1);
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
            'editingCardNo' => ['nullable', 'string', 'max:255'],
            'editingGroupId' => ['required', 'integer', 'min:1'],
        ]);

        $user = ZktecoDeviceUser::query()->withTrashed()->find($this->editingUserId);
        if (! $user || $user->trashed()) {
            session()->flash('error', 'User not found or already removed.');
            $this->cancelEdit();

            return;
        }

        $user->update([
            'name' => $this->editingName,
            'status' => $this->editingStatus,
            'card_no' => $this->editingCardNo === '' ? null : $this->editingCardNo,
            'group_id' => $this->editingGroupId,
        ]);

        app(DeviceCommandQueue::class)->queueUserRegistration([
            'device_sn' => $user->device_sn,
            'employeeId' => $user->employee_id,
            'pin' => (int) $user->pin,
            'name' => $user->name,
            'card_no' => $user->card_no,
            'group_id' => $user->group_id,
            'disabled' => false,
        ]);

        $this->cancelEdit();
        session()->flash('status', 'User updated and sync queued.');
    }

    public function deleteUser(int $id): void
    {
        $this->authorizePermission('zkteco.register.view');
        $user = ZktecoDeviceUser::query()->withTrashed()->find($id);
        if (! $user) {
            session()->flash('status', 'User already absent in local cache.');

            return;
        }

        if ($user->trashed()) {
            session()->flash('status', 'User already removed from the local database.');

            return;
        }

        app(DeviceCommandQueue::class)->queueUserDeletionAndRemoveFromDatabase($user);
        session()->flash('status', 'User deleted and device command queued.');
    }

    public function cancelEdit(): void
    {
        $this->reset(['editingUserId', 'editingName', 'editingStatus', 'editingCardNo', 'editingGroupId']);
        $this->editingStatus = 'active';
        $this->editingGroupId = 1;
    }

    public function toggleMaintenancePanel(): void
    {
        $this->authorizePermission('zkteco.dashboard.view');
        $this->maintenancePanelOpen = ! $this->maintenancePanelOpen;

        if (! $this->maintenancePanelOpen) {
            $this->cancelMaintenance();
        }
    }

    public function previewMaintenance(?string $mode = null): void
    {
        $this->authorizePermission('zkteco.dashboard.maintenance');

        if (app(ZktecoPruneProgress::class)->isActive()) {
            session()->flash('error', 'Daily prune is already running. Wait for it to finish before starting another.');

            return;
        }

        $service = app(ZktecoDatabaseMaintenanceService::class);
        $this->maintenanceMode = ZktecoDatabaseMaintenanceService::MODE_SCHEDULED;
        $this->maintenancePreview = $service->preview(
            ZktecoDatabaseMaintenanceService::MODE_SCHEDULED,
            $service->scheduledOptions()
        );
        $this->maintenanceResult = null;
        $this->maintenanceAcknowledged = false;
        $this->showMaintenanceConfirm = false;
    }

    public function openMaintenanceConfirm(): void
    {
        $this->authorizePermission('zkteco.dashboard.maintenance');

        if ($this->maintenancePreview === null || $this->maintenanceMode === '') {
            return;
        }

        $this->showMaintenanceConfirm = true;
    }

    public function runMaintenance(): void
    {
        $this->authorizePermission('zkteco.dashboard.maintenance');

        if (! $this->maintenanceAcknowledged || $this->maintenancePreview === null) {
            return;
        }

        $progress = app(ZktecoPruneProgress::class);
        if ($progress->isActive()) {
            session()->flash('error', 'Daily prune is already running. Wait for it to finish before starting another.');
            $this->showMaintenanceConfirm = false;

            return;
        }

        $this->maintenanceRunning = true;

        try {
            if (! app(ZktecoPruneProcess::class)->startDetached()) {
                session()->flash('error', 'Could not start daily prune.');

                return;
            }
            $progress->stage('queued');
            $this->showMaintenanceConfirm = false;
            $this->maintenanceAcknowledged = false;
            $this->maintenancePreview = null;
            session()->flash('status', 'Daily prune started in a new process. Watch the progress bar. Database size drops only after VACUUM FULL.');
        } finally {
            $this->maintenanceRunning = false;
        }
    }

    public function cancelMaintenance(): void
    {
        $this->maintenancePreview = null;
        $this->maintenanceResult = null;
        $this->maintenanceMode = '';
        $this->showMaintenanceConfirm = false;
        $this->maintenanceAcknowledged = false;
        $this->maintenanceRunning = false;
    }

    public function render()
    {
        $this->authorizePermission('zkteco.dashboard.view');
        $service = app(ZktecoDashboardService::class);
        $devices = $this->accessControl()->applySectorScope(
            AttendanceDevice::query()->where('device_type', 'zkteco')
        );
        $request = request();
        $request->merge([
            'device_sn' => $this->deviceFilter !== '' ? $this->deviceFilter : null,
            'method' => $this->rawMethod !== '' ? $this->rawMethod : null,
            'endpoint' => $this->rawEndpoint !== '' ? $this->rawEndpoint : null,
            'hours' => $this->timelineHours,
        ]);

        $stats = $service->stats(auth()->user());
        $events = $this->tab === 'events' ? $service->accessEvents($request, auth()->user()) : collect();
        $statuses = $this->tab === 'doors' ? $service->deviceStatus($request, auth()->user()) : collect();
        $users = $this->tab === 'users' ? $service->users($request, auth()->user()) : collect();
        $logs = $this->tab === 'logs' ? $service->rawLogs($request, auth()->user()) : collect();
        $timeline = $service->timeline($request, auth()->user());
        $endpointTraffic = $this->shapeEndpointTraffic($stats['endpoint_traffic'] ?? $stats['endpoint_stats'] ?? []);
        $connectedDevices = $this->shapeConnectedDevices($stats['connected_devices'] ?? $stats['devices'] ?? []);
        $syncTargets = $this->shapeSyncTargets($stats['sync_targets'] ?? []);

        if ($this->syncDeviceSn === '' && ! empty($syncTargets)) {
            $preferred = collect($syncTargets)->firstWhere('is_approved', true) ?? $syncTargets[0];
            $this->syncDeviceSn = (string) ($preferred['sn'] ?? '');
        }

        $pendingApproval = (int) ($stats['pending_approval_devices'] ?? 0);
        $deviceMeta = (int) ($stats['online_devices'] ?? 0).' online';
        if ($pendingApproval > 0) {
            $deviceMeta .= ' · '.$pendingApproval.' pending approval';
        }

        $selectedSync = $this->syncDeviceSn !== ''
            ? collect($syncTargets)->firstWhere('sn', $this->syncDeviceSn)
            : null;

        $canonicalSyncSn = $this->resolveCanonicalDeviceSn($this->syncDeviceSn);

        $lastUserQueryStatus = $canonicalSyncSn !== ''
            ? app(DeviceCommandQueue::class)->lastUserQueryStatusForDevice($canonicalSyncSn)
            : null;

        if ($canonicalSyncSn !== '' && $this->lastUserImportLabel === null) {
            $lastImport = $service->lastUserImportAt($canonicalSyncSn);
            $this->lastUserImportLabel = $lastImport?->diffForHumans();
        }

        $syncInitLoopDetected = $canonicalSyncSn !== ''
            && $service->deviceInitLoopDetected($canonicalSyncSn);

        $syncEndpointWarning = $canonicalSyncSn !== ''
            && ($selectedSync['is_online'] ?? false)
            && $service->deviceLacksCommandPoll($canonicalSyncSn);

        $maintenanceService = app(ZktecoDatabaseMaintenanceService::class);
        $pruneProgress = app(ZktecoPruneProgress::class)->snapshot();
        $storageOverview = $this->maintenancePanelOpen
            ? $maintenanceService->storageOverview()
            : null;
        $storedBodyRows = $storageOverview['lifecycle']['stored_body_rows']
            ?? ZktecoRawLog::query()->whereNotNull('raw_body')->count();

        return view('livewire.zkteco.zkteco-dashboard-page', [
            'deviceCount' => count($stats['devices'] ?? []),
            'onlineDevices' => (int) ($stats['online_devices'] ?? 0),
            'deviceMeta' => $deviceMeta,
            'userCount' => (int) ($stats['users'] ?? 0),
            'accessToday' => (int) ($stats['access_today'] ?? 0),
            'totalLogs' => (int) ($stats['total_logs'] ?? 0),
            'alarmEvents' => (int) ($stats['alarm_events'] ?? 0),
            'lastHeartbeat' => $stats['last_heartbeat'] ?? null,
            'endpointStats' => $endpointTraffic,
            'endpointTraffic' => $endpointTraffic,
            'uploadStats' => $stats['upload_stats'] ?? [],
            'connectedDevices' => $connectedDevices,
            'syncTargets' => $syncTargets,
            'selectedSync' => $selectedSync,
            'selectedSyncApproved' => (bool) ($selectedSync['is_approved'] ?? false),
            'lastUserQueryStatus' => $lastUserQueryStatus,
            'syncStatusMessage' => $this->syncStatusMessage,
            'lastUserImportLabel' => $this->lastUserImportLabel,
            'syncEndpointWarning' => $syncEndpointWarning,
            'syncInitLoopDetected' => $syncInitLoopDetected,
            'deviceOptions' => (clone $devices)->get(['device_sn', 'device_name']),
            'events' => $events,
            'statuses' => $statuses,
            'users' => $users,
            'logs' => $logs,
            'timeline' => $timeline['timeline'] ?? [],
            'lastRefreshedAt' => now()->format('H:i:s'),
            'storageOverview' => $storageOverview,
            'pruneProgress' => $pruneProgress,
            'storedBodyRows' => (int) $storedBodyRows,
            'canRunMaintenance' => $this->canPermission('zkteco.dashboard.maintenance'),
            'purgeDayOptions' => $maintenanceService->allowedPurgeDays(),
        ])->layout('layouts.app');
    }

    private function shapeEndpointTraffic(array $endpointTraffic): array
    {
        $maxCount = (int) collect($endpointTraffic)->max(fn (array $row) => (int) ($row['count'] ?? $row['cnt'] ?? 0));
        $maxCount = $maxCount > 0 ? $maxCount : 1;

        return collect($endpointTraffic)
            ->values()
            ->map(function (array $row, int $index) use ($maxCount) {
                $count = (int) ($row['count'] ?? $row['cnt'] ?? 0);
                $method = strtoupper((string) ($row['method'] ?? ''));
                $progress = (int) ($row['progress_percent'] ?? round(($count / $maxCount) * 100));

                return [
                    'rank' => (int) ($row['rank'] ?? ($index + 1)),
                    'endpoint' => (string) ($row['endpoint'] ?? ''),
                    'method' => $method,
                    'count' => $count,
                    'cnt' => $count,
                    'progress_percent' => max(0, min(100, $progress)),
                    'method_variant' => $this->endpointMethodVariant($method),
                    'last_hit' => $row['last_hit'] ?? null,
                ];
            })
            ->all();
    }

    private function shapeConnectedDevices(array $devices): array
    {
        return collect($devices)
            ->map(function (array $device) {
                $lastSeen = $this->asCarbon($device['last_seen'] ?? null);
                $isOnline = (bool) ($device['is_online'] ?? false);
                $registryStatus = (string) ($device['registry_status'] ?? 'unregistered');

                return [
                    'sn' => (string) ($device['sn'] ?? ''),
                    'name' => (string) ($device['name'] ?? ($device['sn'] ?? 'Unknown')),
                    'ip' => $device['ip'] ?? null,
                    'is_online' => $isOnline,
                    'last_seen' => $lastSeen?->toDateTimeString(),
                    'last_seen_label' => $lastSeen?->diffForHumans() ?? 'Never',
                    'status_label' => $isOnline ? 'Online' : 'Offline',
                    'status_variant' => $isOnline ? 'success' : 'neutral',
                    'registry_status' => $registryStatus,
                    'registry_label' => match ($registryStatus) {
                        'approved' => 'Approved',
                        'pending' => 'Pending',
                        default => 'Unregistered',
                    },
                    'registry_variant' => match ($registryStatus) {
                        'approved' => 'success',
                        'pending' => 'warning',
                        default => 'neutral',
                    },
                    'is_approved' => (bool) ($device['is_approved'] ?? false),
                ];
            })
            ->all();
    }

    private function shapeSyncTargets(array $targets): array
    {
        return collect($targets)
            ->map(function (array $target) {
                $lastSeen = $this->asCarbon($target['last_seen'] ?? null);
                $isOnline = (bool) ($target['is_online'] ?? false);

                return [
                    'sn' => $target['sn'] ?? null,
                    'label' => (string) ($target['name'] ?? ($target['sn'] ?? 'Unknown device')),
                    'ip' => $target['ip'] ?? null,
                    'is_online' => $isOnline,
                    'status_label' => $isOnline ? 'Online' : 'Offline',
                    'last_seen' => $lastSeen?->toDateTimeString(),
                    'last_seen_label' => $lastSeen?->diffForHumans() ?? 'Never',
                    'registry_status' => $target['registry_status'] ?? 'unregistered',
                    'is_approved' => (bool) ($target['is_approved'] ?? false),
                ];
            })
            ->filter(fn (array $target) => filled($target['sn']))
            ->values()
            ->all();
    }

    private function endpointMethodVariant(string $method): string
    {
        return match ($method) {
            'GET' => 'info',
            'POST' => 'success',
            'PUT', 'PATCH' => 'warning',
            'DELETE' => 'danger',
            default => 'neutral',
        };
    }

    private function asCarbon(mixed $value): ?Carbon
    {
        if (! $value) {
            return null;
        }

        return Carbon::parse($value);
    }

    private function resolveCanonicalDeviceSn(string $sn): string
    {
        $sn = trim($sn);
        if ($sn === '') {
            return '';
        }

        $device = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->where(function ($query) use ($sn) {
                $query->where('device_sn', $sn)->orWhere('device_identifier', $sn);
            })
            ->first();

        return $device?->device_sn ?? $sn;
    }
}
