<?php

namespace App\Services\Devices;

use App\Models\AttendanceDevice;
use App\Models\DeviceUserChangeBatch;
use App\Models\DeviceUserChangeTask;
use App\Models\ErpEmployee;
use App\Models\HikvisionDeviceUser;
use App\Models\ZktecoDeviceUser;
use App\Services\Devices\Adapters\HikvisionUserSyncAdapter;
use App\Services\Devices\Adapters\ZktecoUserSyncAdapter;
use App\Services\Hikvision\HikvisionDeviceResolver;
use App\Services\ZKTeco\DeviceCommandQueue;
use App\Services\ZKTeco\ZktecoDevicePresence;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * One employee, one device, one operation.
 *
 * HRM's approve/terminate events and the "purge inactive" action both land
 * here. Reachable devices get the vendor command queued straight away; the rest
 * are persisted as pending tasks and retried by `devices:retry-user-changes`
 * with backoff. A retry only ever replays the exact employee×device task, never
 * a roster resync, so a late device cannot pick up unrelated changes.
 */
class DeviceUserChangeService
{
    public function __construct(
        private ZktecoDevicePresence $presence,
        private DeviceCommandQueue $zktecoQueue,
        private ZktecoUserSyncAdapter $zktecoAdapter,
        private HikvisionUserSyncAdapter $hikvisionAdapter,
        private HikvisionDeviceResolver $resolver,
    ) {}

    /**
     * @param  array{id: int|string, emp_id?: string|null, pin?: int|string|null, name?: string|null, sector_id?: int|string|null}  $employee
     * @return array{devices: list<array<string, mixed>>, summary: array<string, int>, reason?: string}
     */
    public function applyEmployeeEvent(array $employee, string $event, string $source, ?string $requestId = null): array
    {
        $employeeId = (int) ($employee['id'] ?? 0);

        if ($employeeId <= 0) {
            return $this->emptyReport('invalid_employee');
        }

        $status = $event === 'terminated'
            ? ErpEmployee::STATUS_TERMINATED
            : ErpEmployee::STATUS_APPROVED;

        $this->upsertEmployee($employee, $status);

        $action = $status === ErpEmployee::STATUS_TERMINATED
            ? DeviceUserChangeTask::ACTION_DELETE
            : DeviceUserChangeTask::ACTION_ADD;

        return $this->apply([$employeeId], $action, $source, null, $requestId);
    }

    /**
     * @param  list<int>  $employeeIds
     * @param  list<int>|null  $deviceIds  null = every approved syncable device
     * @return array{devices: list<array<string, mixed>>, summary: array<string, int>, reason?: string}
     */
    public function apply(
        array $employeeIds,
        string $action,
        string $source,
        ?array $deviceIds = null,
        ?string $requestId = null,
    ): array {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        $action = $action === DeviceUserChangeTask::ACTION_DELETE
            ? DeviceUserChangeTask::ACTION_DELETE
            : DeviceUserChangeTask::ACTION_ADD;

        $requestId = is_string($requestId) && trim($requestId) !== ''
            ? trim($requestId)
            : (string) Str::uuid();

        // A redelivered lifecycle event must not queue a second set of commands.
        $existing = DeviceUserChangeBatch::query()->where('request_id', $requestId)->first();
        if ($existing !== null) {
            return $this->reportFromSummary((array) ($existing->summary ?? []));
        }

        if ($employeeIds === []) {
            return $this->emptyReport('no_employees');
        }

        $devices = AttendanceDevice::query()
            ->approved()
            ->syncable()
            ->when($deviceIds !== null, fn ($query) => $query->whereIn('id', array_map('intval', $deviceIds)))
            ->orderBy('id')
            ->get();

        if ($devices->isEmpty()) {
            return $this->emptyReport('no_devices');
        }

        $batch = DeviceUserChangeBatch::query()->create([
            'request_id' => $requestId,
            'erp_employee_id' => count($employeeIds) === 1 ? $employeeIds[0] : null,
            'action' => $action,
            'source' => $source,
        ]);

        $deviceRows = [];

        foreach ($devices as $device) {
            $reason = $this->unreachableReason($device);
            $updated = 0;
            $pending = 0;

            foreach ($employeeIds as $employeeId) {
                if ($reason !== null) {
                    $this->recordTask($batch, $device, $employeeId, $action, DeviceUserChangeTask::STATUS_PENDING, $reason);
                    $pending++;

                    continue;
                }

                try {
                    $this->queueAction($device, $employeeId, $action);
                    $this->recordTask($batch, $device, $employeeId, $action, DeviceUserChangeTask::STATUS_QUEUED, null);
                    $updated++;
                } catch (\Throwable $e) {
                    $this->recordTask($batch, $device, $employeeId, $action, DeviceUserChangeTask::STATUS_PENDING, 'queue_error');
                    $pending++;

                    Log::warning('device_user_change.queue_failed', [
                        'device_id' => $device->id,
                        'employee_id' => $employeeId,
                        'action' => $action,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $deviceRows[] = [
                'device_id' => (int) $device->id,
                'device_name' => $device->deviceLabel(),
                'device_type' => (string) $device->device_type,
                'status' => $pending === 0 ? 'updated' : ($updated === 0 ? 'pending' : 'partial'),
                'reason' => $reason,
                'employees' => count($employeeIds),
            ];
        }

        $report = [
            'devices' => $deviceRows,
            'summary' => [
                'updated' => count(array_filter($deviceRows, fn (array $row): bool => $row['status'] === 'updated')),
                'pending' => count(array_filter($deviceRows, fn (array $row): bool => $row['status'] !== 'updated')),
                'employees' => count($employeeIds),
                'tasks' => count($deviceRows) * count($employeeIds),
            ],
        ];

        $batch->update(['summary' => $report]);

        Log::info('device_user_change.applied', [
            'request_id' => $requestId,
            'employee_ids' => $employeeIds,
            'action' => $action,
            'source' => $source,
            'summary' => $report['summary'],
        ]);

        return $report;
    }

    /**
     * Replays only the pending employee×device tasks whose backoff has elapsed.
     *
     * @return array{queued: int, pending: int, expired: int}
     */
    public function retryPending(int $limit = 200): array
    {
        $maxAttempts = max(1, (int) config('devices.change_retry.max_attempts', 6));
        $expireHours = max(1, (int) config('devices.change_retry.expire_hours', 24));
        $backoff = array_values(array_map('intval', (array) config('devices.change_retry.backoff_minutes', [5, 15, 30, 60, 120, 240])));
        $backoff = $backoff !== [] ? $backoff : [5, 15, 30, 60, 120, 240];

        $tasks = DeviceUserChangeTask::query()
            ->where('status', DeviceUserChangeTask::STATUS_PENDING)
            ->where(function ($query): void {
                $query->whereNull('available_at')->orWhere('available_at', '<=', now());
            })
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $queued = 0;
        $pending = 0;
        $expired = 0;

        foreach ($tasks as $task) {
            $expiredAt = $task->created_at?->copy()->addHours($expireHours);
            if (($expiredAt !== null && $expiredAt->isPast()) || $task->attempts >= $maxAttempts) {
                $task->status = DeviceUserChangeTask::STATUS_EXPIRED;
                $task->last_error = 'expired';
                $task->save();
                $expired++;

                continue;
            }

            $device = AttendanceDevice::query()->find($task->attendance_device_id);
            if ($device === null || $device->status !== 'approved') {
                $task->status = DeviceUserChangeTask::STATUS_EXPIRED;
                $task->last_error = 'device_removed';
                $task->save();
                $expired++;

                continue;
            }

            $reason = $this->unreachableReason($device);
            if ($reason !== null) {
                $task->attempts = (int) $task->attempts + 1;
                $task->last_error = $reason;
                $delay = $backoff[min((int) $task->attempts, count($backoff) - 1)] ?? 60;
                $task->available_at = now()->addMinutes(max(1, (int) $delay));
                $task->save();
                $pending++;

                continue;
            }

            try {
                $this->queueAction($device, (int) $task->erp_employee_id, (string) $task->action);
                $task->status = DeviceUserChangeTask::STATUS_QUEUED;
                $task->last_error = null;
                $task->processed_at = now();
                $task->save();
                $queued++;
            } catch (\Throwable $e) {
                $task->attempts = (int) $task->attempts + 1;
                $task->last_error = 'queue_error';
                $task->available_at = now()->addMinutes(max(1, (int) $backoff[0]));
                $task->save();
                $pending++;

                Log::warning('device_user_change.retry_failed', [
                    'task_id' => $task->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['queued' => $queued, 'pending' => $pending, 'expired' => $expired];
    }

    /**
     * The human-readable reason a device cannot take a change right now, or
     * null when it can. Surfaces in the HRM toast.
     */
    public function unreachableReason(AttendanceDevice $device): ?string
    {
        if ($device->device_type === 'zkteco') {
            $sn = trim((string) ($device->device_sn ?: $device->device_identifier));
            if ($sn === '') {
                return 'missing_profile';
            }

            return $this->presence->isOnline($sn) ? null : 'offline';
        }

        if ($device->device_type === 'hikvision') {
            $hikvision = $this->resolver->forAttendanceDevice($device);
            if ($hikvision === null) {
                return 'not_linked';
            }

            $minutes = max(1, (int) config('devices.presence.hikvision_online_minutes', 10));
            $lastSeen = $hikvision->last_seen_at;

            return $lastSeen !== null && $lastSeen->gt(now()->subMinutes($minutes))
                ? null
                : 'offline';
        }

        return 'unsupported';
    }

    /**
     * @param  array{id: int|string, emp_id?: string|null, pin?: int|string|null, name?: string|null, sector_id?: int|string|null}  $employee
     */
    private function upsertEmployee(array $employee, string $status): void
    {
        $employeeId = (int) ($employee['id'] ?? 0);
        $row = ErpEmployee::query()->firstOrNew(['erp_employee_id' => $employeeId]);

        if (! $row->exists) {
            $pin = (int) ($employee['pin'] ?? 0);
            $row->pin = $pin > 0 ? $pin : $employeeId;
            $row->emp_id = (string) ($employee['emp_id'] ?? ($row->emp_id ?? ''));
            $row->synced_at = now();
        }

        $name = trim((string) ($employee['name'] ?? ''));
        if ($name !== '') {
            $row->name = $name;
        }

        $sectorId = (int) ($employee['sector_id'] ?? 0);
        if ($sectorId > 0) {
            $row->sector_id = $sectorId;
        }

        if ($row->employment_status !== $status) {
            $row->status_changed_at = now();
        }

        $row->employment_status = $status;
        $row->save();
    }

    private function queueAction(AttendanceDevice $device, int $employeeId, string $action): void
    {
        if ($action === DeviceUserChangeTask::ACTION_DELETE) {
            $this->queueDelete($device, $employeeId);

            return;
        }

        $name = $this->nameFor($employeeId);

        $queued = match ($device->device_type) {
            'zkteco' => $this->zktecoAdapter->push($device, $employeeId, $name),
            'hikvision' => $this->hikvisionAdapter->push($device, $employeeId, $name),
            default => false,
        };

        if (! $queued) {
            throw new \RuntimeException('The device could not be resolved, so no command was queued.');
        }
    }

    private function queueDelete(AttendanceDevice $device, int $employeeId): void
    {
        if ($device->device_type === 'zkteco') {
            $sn = trim((string) ($device->device_sn ?: $device->device_identifier));

            // Queue first, then flip the local row: a delete command must exist
            // even when the row was already soft-deleted, and marking it deleted
            // before queueing would make the adapter refuse to build the command.
            $user = ZktecoDeviceUser::withTrashed()
                ->where('device_sn', $sn)
                ->where('pin', $employeeId)
                ->first();

            if ($user === null) {
                $user = ZktecoDeviceUser::query()->create([
                    'device_sn' => $sn,
                    'employee_id' => $employeeId,
                    'pin' => $employeeId,
                    'name' => $this->nameFor($employeeId),
                    'sector_id' => $device->sector_id,
                    'status' => 'active',
                ]);
            }

            $this->zktecoQueue->queueUserDeletionAndRemoveFromDatabase($user);

            return;
        }

        if ($device->device_type === 'hikvision') {
            $hikvision = $this->resolver->forAttendanceDevice($device);

            if ($hikvision === null || ! $this->hikvisionAdapter->delete($device, $employeeId)) {
                throw new \RuntimeException('The Hikvision device could not be resolved.');
            }

            // Keep the local roster honest immediately; the reconcile command
            // promotes rows again only if the terminal still reports the user.
            HikvisionDeviceUser::query()
                ->where('device_id', $hikvision->device_id)
                ->where('employee_no', (string) $employeeId)
                ->update(['status' => 'deleted']);

            return;
        }

        throw new \RuntimeException('Unsupported device type.');
    }

    private function recordTask(
        DeviceUserChangeBatch $batch,
        AttendanceDevice $device,
        int $employeeId,
        string $action,
        string $status,
        ?string $reason,
    ): void {
        // One pending task per employee×device: a second offline event for the
        // same employee refreshes the existing row instead of stacking retries.
        $task = DeviceUserChangeTask::query()
            ->where('attendance_device_id', $device->id)
            ->where('erp_employee_id', $employeeId)
            ->where('status', DeviceUserChangeTask::STATUS_PENDING)
            ->first();

        if ($task === null) {
            $task = new DeviceUserChangeTask([
                'attendance_device_id' => $device->id,
                'erp_employee_id' => $employeeId,
            ]);
        }

        $backoff = array_values(array_map('intval', (array) config('devices.change_retry.backoff_minutes', [5, 15, 30, 60, 120, 240])));

        $task->batch_id = $batch->id;
        $task->device_sn = (string) ($device->device_sn ?: $device->device_identifier);
        $task->device_type = (string) $device->device_type;
        $task->pin = (string) $employeeId;
        $task->action = $action;
        $task->status = $status;
        $task->last_error = $reason;
        $task->available_at = $status === DeviceUserChangeTask::STATUS_PENDING
            ? now()->addMinutes(max(1, (int) ($backoff[0] ?? 5)))
            : null;
        $task->processed_at = $status === DeviceUserChangeTask::STATUS_QUEUED ? now() : null;

        if ($status === DeviceUserChangeTask::STATUS_PENDING && $task->exists) {
            // A fresh offline report restarts the backoff window.
            $task->attempts = 0;
        }

        $task->save();
    }

    private function nameFor(int $employeeId): string
    {
        $employee = ErpEmployee::query()->find($employeeId);

        return $employee?->deviceDisplayName() ?? 'Employee ('.$employeeId.')';
    }

    /**
     * @return array{devices: list<array<string, mixed>>, summary: array<string, int>, reason?: string}
     */
    private function emptyReport(string $reason): array
    {
        return [
            'devices' => [],
            'summary' => ['updated' => 0, 'pending' => 0, 'employees' => 0, 'tasks' => 0],
            'reason' => $reason,
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array{devices: list<array<string, mixed>>, summary: array<string, int>, reason?: string}
     */
    private function reportFromSummary(array $summary): array
    {
        if (isset($summary['devices']) && isset($summary['summary'])) {
            return $summary;
        }

        return $this->emptyReport('duplicate_request');
    }
}
