<?php

namespace App\Http\Presenters\Integration;

use App\Models\AttendanceDevice;
use App\Models\ZktecoAccessEvent;
use App\Models\ZktecoDeviceCommand;
use App\Models\ZktecoDeviceStatus;
use App\Models\ZktecoDeviceUser;
use App\Models\ZktecoRawLog;
use App\Services\ZKTeco\ZktecoDashboardService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class ZktecoIntegrationPresenter
{
    public function __construct(private ZktecoDashboardService $dashboardService) {}

    /**
     * @param  array<string, mixed>  $stats
     * @return array<string, mixed>
     */
    public function stats(array $stats): array
    {
        $stats['today_events'] = (int) ($stats['access_today'] ?? 0);
        $stats['total_users'] = (int) ($stats['users'] ?? 0);

        return $stats;
    }

    /**
     * @return array<string, mixed>
     */
    public function paginatedTab(LengthAwarePaginator $paginator, string $itemsKey): array
    {
        $items = collect($paginator->items())->map(function ($item) use ($itemsKey) {
            return match ($itemsKey) {
                'events' => $this->mapAccessEvent($item),
                'states' => $this->mapDeviceStatus($item),
                'users' => $this->mapDeviceUser($item),
                default => $item,
            };
        })->values()->all();

        return [
            $itemsKey => $items,
            'data' => $items,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, array{id: int, name: string, isFarm: bool, sectorCode: int|null}>  $sectors
     * @param  \Illuminate\Database\Eloquent\Collection<int, AttendanceDevice>  $devices
     * @return array<string, mixed>
     */
    public function registrationOptions(Collection $sectors, $devices, bool $erpEnabled, bool $erpSessionAvailable): array
    {
        $flatDevices = $devices->map(fn (AttendanceDevice $device) => $this->mapRegistrationDevice($device))->values();

        return [
            'sectors' => $sectors->map(fn (array $sector) => [
                'id' => $sector['id'],
                'name' => $sector['name'],
                'sectorCode' => $sector['sectorCode'] ?? null,
                'label' => $sector['name'],
                'devices' => $devices
                    ->where('sector_id', $sector['id'])
                    ->map(fn (AttendanceDevice $device) => $this->mapRegistrationDevice($device))
                    ->values(),
            ])->values(),
            'devices' => $flatDevices,
            'erp_enabled' => $erpEnabled,
            'erp_session_available' => $erpSessionAvailable,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $employees
     * @return array<string, mixed>
     */
    public function employeeOptions(?int $sectorId, Collection $employees, bool $usedLegacyFallback): array
    {
        $registrations = ZktecoDeviceUser::query()
            ->whereNull('deleted_at')
            ->where('status', '!=', 'deleted')
            ->get(['employee_id', 'device_sn', 'name']);

        $deviceNames = AttendanceDevice::query()
            ->where('device_type', 'zkteco')
            ->get(['device_sn', 'device_identifier', 'device_name'])
            ->flatMap(fn (AttendanceDevice $device) => [
                (string) $device->device_sn => $device->device_name ?: $device->device_sn,
                (string) $device->device_identifier => $device->device_name ?: $device->device_identifier,
            ]);

        return [
            'sectorId' => $sectorId,
            'employees' => $employees->map(function (array $employee) use ($registrations, $deviceNames) {
                $id = (int) ($employee['id'] ?? 0);
                $name = (string) ($employee['name'] ?? 'Unknown');
                $empCode = $employee['emp_code'] ?? null;
                $label = $empCode
                    ? "{$name} ({$empCode})"
                    : "{$name} ({$id})";

                $registration = $registrations->first(fn (ZktecoDeviceUser $row) => (int) $row->employee_id === $id);
                $deviceSn = $registration?->device_sn;
                $deviceName = $deviceSn ? ($deviceNames[$deviceSn] ?? $deviceSn) : null;

                return array_merge($employee, [
                    'label' => $label,
                    'currentDeviceIdentifier' => $deviceSn,
                    'currentDeviceName' => $deviceName,
                ]);
            })->values(),
            'used_legacy_fallback' => $usedLegacyFallback,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function deviceUsersList(LengthAwarePaginator $paginator): array
    {
        $users = collect($paginator->items())
            ->map(fn ($item) => $this->mapDeviceUser($item))
            ->values()
            ->all();

        return [
            'users' => $users,
            'data' => $users,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /**
     * @return array<string, int>
     */
    public function registrationStats(): array
    {
        return [
            'total_users' => ZktecoDeviceUser::query()->count(),
            'pending_commands' => ZktecoDeviceCommand::query()->where('status', 'pending')->count(),
            'sent_commands' => ZktecoDeviceCommand::query()->where('status', 'sent')->count(),
            'acked_commands' => ZktecoDeviceCommand::query()->where('status', 'acked')->count(),
            'active_users' => ZktecoDeviceUser::query()->where('status', 'active')->count(),
            'approved_devices' => AttendanceDevice::query()
                ->where('device_type', 'zkteco')
                ->where('status', 'approved')
                ->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function commandStatus(string $deviceSn, int $pin): array
    {
        $summary = $this->dashboardService->commandSummaryForUser($deviceSn, $pin);
        $commands = ZktecoDeviceCommand::query()
            ->where('device_sn', $deviceSn)
            ->where('pin', $pin)
            ->latest()
            ->limit(10)
            ->get();

        return [
            'summary' => $summary,
            'commands' => $commands,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function registeredUser(ZktecoDeviceUser $user): array
    {
        return [
            'user' => $this->mapDeviceUser($user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function mapDeviceUser(ZktecoDeviceUser $user): array
    {
        $summary = $this->dashboardService->commandSummaryForUser(
            (string) $user->device_sn,
            (int) $user->pin
        );

        return [
            'id' => $user->id,
            'device_sn' => $user->device_sn,
            'sectorId' => $user->sector_id,
            'sector_id' => $user->sector_id,
            'employee_id' => $user->employee_id,
            'employeeId' => $user->employee_id,
            'pin' => (int) $user->pin,
            'name' => $user->name,
            'privilege' => $user->privilege,
            'card_no' => $user->card_no,
            'card' => $user->card_no,
            'group_id' => $user->group_id,
            'group' => $user->group_id,
            'disabled' => (bool) $user->disabled,
            'status' => $user->status,
            'sync_status' => $this->resolveSyncStatus($user, $summary),
            'synced_at' => $user->updated_at?->toDateTimeString(),
            'employee' => [
                'id' => $user->employee_id,
                'name' => $user->name,
                'emp_id' => $user->employee_id,
            ],
        ];
    }

    /**
     * @param  array{pending?: int, sent?: int, acked?: int, failed?: int}  $summary
     */
    private function resolveSyncStatus(ZktecoDeviceUser $user, array $summary): string
    {
        if ($user->trashed() || ($user->status ?? '') === 'deleted') {
            return 'failed';
        }

        if (($summary['failed'] ?? 0) > 0) {
            return 'failed';
        }

        if (($summary['pending'] ?? 0) > 0 || ($summary['sent'] ?? 0) > 0) {
            return 'syncing';
        }

        if (($summary['acked'] ?? 0) > 0 || ($user->status ?? '') === 'active') {
            return 'synced';
        }

        return 'pending';
    }

    /**
     * @return array<string, mixed>
     */
    private function mapAccessEvent(ZktecoAccessEvent $event): array
    {
        return [
            'id' => $event->id,
            'time' => $event->event_time?->toDateTimeString(),
            'event_time' => $event->event_time?->toDateTimeString(),
            'recorded_at' => $event->recorded_at?->toDateTimeString(),
            'device_sn' => $event->device_sn,
            'pin' => $event->pin,
            'event_label' => $event->event_label,
            'event_category' => $event->event_category,
            'door' => $event->door_number,
            'in_out' => $event->in_out_label,
            'verify_label' => $event->verify_label,
            'mask_flag' => $event->mask_flag,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapDeviceStatus(ZktecoDeviceStatus $status): array
    {
        return [
            'id' => $status->id,
            'time' => $status->status_time?->toDateTimeString(),
            'status_time' => $status->status_time?->toDateTimeString(),
            'device_sn' => $status->device_sn,
            'sensor' => $status->sensor,
            'relay' => $status->relay,
            'door' => $status->door,
            'alarm' => $status->alarm,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRegistrationDevice(AttendanceDevice $device): array
    {
        $identifier = (string) ($device->device_identifier ?: $device->device_sn);
        $name = (string) ($device->device_name ?: $identifier);

        return [
            'id' => $device->id,
            'device_sn' => $device->device_sn,
            'deviceIdentifier' => $identifier,
            'device_identifier' => $identifier,
            'deviceName' => $name,
            'device_name' => $name,
            'label' => $name,
            'sectorId' => $device->sector_id,
            'sector_id' => $device->sector_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rawLogs(LengthAwarePaginator $paginator): array
    {
        $items = collect($paginator->items())->map(function (ZktecoRawLog $log) {
            return [
                'id' => $log->id,
                'created_at' => $log->created_at?->toDateTimeString(),
                'endpoint' => $log->endpoint,
                'method' => $log->method,
                'device_sn' => $log->device_sn,
                'ip' => $log->ip,
                'body' => $log->raw_body,
                'raw_body' => $log->raw_body,
            ];
        })->values()->all();

        return [
            'data' => $items,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

}
