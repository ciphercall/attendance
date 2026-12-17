<?php

namespace App\Services\Devices\Adapters;

use App\Models\AttendanceDevice;
use App\Models\ZktecoDeviceUser;
use App\Services\Devices\DeviceUserTemplateService;
use App\Services\ZKTeco\DeviceCommandQueue;

class ZktecoUserSyncAdapter implements DeviceUserSyncAdapter
{
    public function __construct(
        private DeviceCommandQueue $queue,
        private DeviceUserTemplateService $templates,
    ) {}

    public function push(AttendanceDevice $device, int $employeeId, string $name): bool
    {
        $deviceSn = (string) ($device->device_sn ?: $device->device_identifier);
        if ($deviceSn === '' || $employeeId <= 0) {
            return false;
        }

        $deviceUser = ZktecoDeviceUser::query()
            ->where('device_sn', $deviceSn)
            ->where('pin', $employeeId)
            ->first();

        $fingerprint = $this->templates->latest($employeeId, 'zkteco', 'fingerprint');
        $fingerprintTemplate = $fingerprint?->template ?? $deviceUser?->fingerprint_template;
        $cardNo = $this->templates->latestAnyVendor($employeeId, 'card', ['zkteco', 'hikvision'])?->template
            ?? $deviceUser?->card_no;

        $payload = [
            'device_sn' => $deviceSn,
            'sector_id' => $device->sector_id,
            'employeeId' => $employeeId,
            'pin' => $employeeId,
            'name' => $name,
        ];

        // Only pass keys that carry a value: queueUserRegistration clears the
        // stored template when the key exists with a null value.
        // Card and keypad password are portable across vendors; face and
        // fingerprint templates are not.
        $optional = [
            'card_no' => $cardNo,
            'device_password' => $this->templates->latestAnyVendor($employeeId, 'password', ['zkteco', 'hikvision'])?->template,
            'face_template' => $this->templates->latest($employeeId, 'zkteco', 'face')?->template,
            'fingerprint_template' => $fingerprintTemplate,
        ];

        foreach ($optional as $key => $value) {
            if (is_string($value) && trim($value) !== '') {
                $payload[$key] = $value;
            }
        }

        $this->queue->queueUserRegistration($payload);

        return true;
    }

    public function delete(AttendanceDevice $device, int $employeeId): bool
    {
        $deviceSn = (string) ($device->device_sn ?: $device->device_identifier);
        if ($deviceSn === '') {
            return false;
        }

        $user = ZktecoDeviceUser::query()
            ->where('device_sn', $deviceSn)
            ->where('pin', $employeeId)
            ->first();

        if ($user === null) {
            return false;
        }

        $this->queue->queueUserDeletion($user);

        return true;
    }

    public function query(AttendanceDevice $device): bool
    {
        $deviceSn = (string) ($device->device_sn ?: $device->device_identifier);
        if ($deviceSn === '') {
            return false;
        }

        $this->queue->queueUsersQuery($deviceSn);

        return true;
    }

    public function requestBiometrics(AttendanceDevice $device, ?int $employeeId = null): bool
    {
        $deviceSn = (string) ($device->device_sn ?: $device->device_identifier);
        if ($deviceSn === '') {
            return false;
        }

        $this->queue->queueBiometricQuery($deviceSn, $employeeId);

        return true;
    }
}
