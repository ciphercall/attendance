<?php

namespace App\Services;

use App\Models\AttendanceDevice;
use App\Models\User;
use App\Services\Erp\ErpApiClient;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

class AttendanceDeviceRegistryService
{
    public function __construct(private ErpApiClient $erpApi) {}

    public function registerZktecoDevice(string $deviceSn, array $payload = []): ?AttendanceDevice
    {
        $deviceSn = trim($deviceSn);
        if ($deviceSn === '') {
            return null;
        }

        $device = $this->findRegistrationRow('zkteco', $deviceSn);
        $restored = $this->restoreRegistrationRow($device);

        $device->device_sn = $deviceSn;
        $device->device_name = $payload['deviceName'] ?? $payload['device_name'] ?? $deviceSn;

        if (! $device->exists || $restored) {
            $device->status = 'pending';
        }

        $device->save();

        return $device->fresh();
    }

    public function registerHikvisionDevice(string $deviceId, array $payload = []): ?AttendanceDevice
    {
        $deviceId = trim($deviceId);
        if ($deviceId === '') {
            return null;
        }

        $device = $this->findRegistrationRow('hikvision', $deviceId);
        $restored = $this->restoreRegistrationRow($device);

        if (! $device->exists || $restored) {
            $device->status = 'pending';
        }

        if (! $device->device_sn) {
            $device->device_sn = $deviceId;
        }

        $device->device_name = $payload['deviceName']
            ?? $payload['device_name']
            ?? $device->device_name
            ?? 'Hikvision '.$deviceId;

        // The same-model biometric propagation filter reads this row's model.
        // Registration meta usually has none, so this only fills it when the
        // terminal's deviceInfo reply (or a caller) supplied one.
        $model = $payload['model'] ?? $payload['deviceModel'] ?? null;
        if ((! $device->model || trim((string) $device->model) === '') && is_string($model) && trim($model) !== '') {
            $device->model = trim($model);
        }

        $device->save();

        return $device->fresh();
    }

    public function registerAndroidDevice(array $payload): ?AttendanceDevice
    {
        $employeeId = is_numeric($payload['employeeId'] ?? null) ? (int) $payload['employeeId'] : null;

        $identifier = trim((string) ($payload['deviceIdentifier'] ?? ''));
        if ($identifier === '' && $employeeId) {
            $identifier = 'android-employee-'.$employeeId;
        }
        if ($identifier === '') {
            return null;
        }

        $device = $this->findRegistrationRow('android', $identifier);

        if ($device->status === 'ignored' && ! $device->trashed()) {
            return $device;
        }

        $restored = $this->restoreRegistrationRow($device);

        if (! $device->exists || $restored) {
            $device->status = 'pending';
        }

        $device->device_name = $payload['deviceName']
            ?? $payload['deviceModel']
            ?? $device->device_name
            ?? 'Android Attendance App';

        if ($employeeId && $this->erpApi->isEnabled()) {
            $sectorId = $this->resolveSectorIdForAndroidDevice($employeeId);
            if ($sectorId !== null && ! $device->sector_id) {
                $device->sector_id = $sectorId;
            }
        }

        $device->save();

        if ($employeeId) {
            $this->collapseAndroidOwnerDuplicates($device, $employeeId, $identifier);
        }

        return $device->fresh();
    }

    /**
     * A removed device keeps its registry row (soft deleted) so re-registering
     * the same terminal restores the same id instead of orphaning the children
     * keyed by it.
     */
    private function findRegistrationRow(string $deviceType, string $identifier): AttendanceDevice
    {
        return AttendanceDevice::withTrashed()->firstOrNew([
            'device_type' => $deviceType,
            'device_identifier' => $identifier,
        ]);
    }

    private function restoreRegistrationRow(AttendanceDevice $device): bool
    {
        if (! $device->trashed()) {
            return false;
        }

        $device->deleted_at = null;

        return true;
    }

    protected function resolveSectorIdForAndroidDevice(int $employeeId): ?int
    {
        $token = trim((string) config('erp.token', ''));
        $employee = $this->erpApi->findEmployeeWithToken($token !== '' ? $token : null, $employeeId);

        if ($employee === null) {
            return null;
        }

        $sectorId = $employee['sector_id'] ?? $employee['sectorId'] ?? null;

        return is_numeric($sectorId) ? (int) $sectorId : null;
    }

    protected function collapseAndroidOwnerDuplicates(
        AttendanceDevice $current,
        int $employeeId,
        string $identifier
    ): void {
        $prefix = 'android-employee-'.$employeeId;

        AttendanceDevice::query()
            ->where('device_type', 'android')
            ->whereKeyNot($current->id)
            ->where('status', '!=', 'ignored')
            ->where(function ($query) use ($prefix, $identifier) {
                $query->where('device_identifier', 'like', $prefix.'%')
                    ->orWhere('device_identifier', $identifier);
            })
            ->update(['status' => 'ignored']);
    }

    public function approve(AttendanceDevice $device, ?User $actor, int $sectorId, ?string $erpSessionToken = null): AttendanceDevice
    {
        if ($this->erpApi->isEnabled()) {
            if (! $this->erpApi->sectorExists($sectorId, $erpSessionToken)) {
                throw new AuthorizationException('Invalid sector selected.');
            }
        }

        if ($device->device_type === 'zkteco') {
            $conflict = AttendanceDevice::query()
                ->where('device_type', 'zkteco')
                ->where('sector_id', $sectorId)
                ->where('status', 'approved')
                ->whereKeyNot($device->id)
                ->exists();

            if ($conflict) {
                throw new AuthorizationException('Only one approved ZKTeco device is allowed per sector.');
            }
        }

        $device->update([
            'sector_id' => $sectorId,
            'status' => 'approved',
        ]);

        return $device->fresh();
    }

    public function deviceApprovalStateForAttendanceRequest(object $request): array
    {
        // The row's sector belongs to the employee; the device sector is the
        // provenance used to verify the terminal, so a cross-sector punch is not
        // flagged as ineligible.
        $sectorId = (int) ($request->device_sector_id ?? $request->sector_id ?? 0);
        $deviceIdentifier = (string) ($request->device_identifier ?? '');

        if ($deviceIdentifier === '') {
            return ['eligible' => true, 'message' => ''];
        }

        $device = AttendanceDevice::query()
            ->where('device_identifier', $deviceIdentifier)
            ->orWhere('device_sn', $deviceIdentifier)
            ->first();

        if (! $device) {
            return [
                'eligible' => false,
                'message' => 'Source device is not registered yet.',
            ];
        }

        // Android approval is optional: a phone may punch and be approved later.
        // Only a rejected phone blocks; a terminal still has to be approved.
        $isAndroid = strtolower((string) ($device->device_type ?? '')) === 'android';
        $blocksApproval = $isAndroid
            ? $device->status === 'rejected'
            : $device->status !== 'approved';

        if ($blocksApproval) {
            return [
                'eligible' => false,
                'message' => $isAndroid
                    ? 'Source device was rejected.'
                    : 'Source device is pending approval.',
            ];
        }

        if ($sectorId > 0 && (int) $device->sector_id !== $sectorId) {
            return [
                'eligible' => false,
                'message' => 'Source device sector does not match the request sector.',
            ];
        }

        return ['eligible' => true, 'message' => ''];
    }

    /**
     * @param  iterable<object>  $rows
     * @return array<int, array{eligible: bool, message: string}>
     */
    public function deviceApprovalStatesForRows(iterable $rows): array
    {
        $rowList = collect($rows);
        $identifiers = $rowList->pluck('device_identifier')->filter()->unique()->values();

        $devicesByIdentifier = collect();
        if ($identifiers->isNotEmpty()) {
            $devices = AttendanceDevice::query()
                ->where(function ($query) use ($identifiers) {
                    $query->whereIn('device_identifier', $identifiers)
                        ->orWhereIn('device_sn', $identifiers);
                })
                ->get();

            foreach ($devices as $device) {
                if ($device->device_identifier) {
                    $devicesByIdentifier[(string) $device->device_identifier] = $device;
                }
                if ($device->device_sn) {
                    $devicesByIdentifier[(string) $device->device_sn] = $device;
                }
            }
        }

        $states = [];
        foreach ($rowList as $row) {
            $states[(int) $row->id] = $this->resolveDeviceApprovalState($row, $devicesByIdentifier);
        }

        return $states;
    }

    /**
     * @param  Collection<string, AttendanceDevice>  $devicesByIdentifier
     * @return array{eligible: bool, message: string}
     */
    private function resolveDeviceApprovalState(object $request, Collection $devicesByIdentifier): array
    {
        $sectorId = (int) ($request->device_sector_id ?? $request->sector_id ?? 0);
        $deviceIdentifier = (string) ($request->device_identifier ?? '');

        if ($deviceIdentifier === '') {
            return ['eligible' => true, 'message' => ''];
        }

        $device = $devicesByIdentifier->get($deviceIdentifier);

        if (! $device) {
            return [
                'eligible' => false,
                'message' => 'Source device is not registered yet.',
            ];
        }

        // Android approval is optional: a phone may punch and be approved later.
        // Only a rejected phone blocks; a terminal still has to be approved.
        $isAndroid = strtolower((string) ($device->device_type ?? '')) === 'android';
        $blocksApproval = $isAndroid
            ? $device->status === 'rejected'
            : $device->status !== 'approved';

        if ($blocksApproval) {
            return [
                'eligible' => false,
                'message' => $isAndroid
                    ? 'Source device was rejected.'
                    : 'Source device is pending approval.',
            ];
        }

        if ($sectorId > 0 && (int) $device->sector_id !== $sectorId) {
            return [
                'eligible' => false,
                'message' => 'Source device sector does not match the request sector.',
            ];
        }

        return ['eligible' => true, 'message' => ''];
    }
}
