<?php

namespace App\Services\Hikvision;

use App\Models\HikvisionDevice;
use App\Services\AttendanceDeviceRegistryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class HikvisionDeviceRegistryService
{
    public function __construct(
        private AttendanceDeviceRegistryService $attendanceRegistry,
        private HikvisionDeviceResolver $resolver,
    ) {}

    /**
     * First contact always creates a pending registry row. A device only feeds
     * attendance after an operator approves it and assigns a sector.
     *
     * @param  array<string, mixed>  $meta
     */
    public function register(string $deviceId, array $meta = []): ?HikvisionDevice
    {
        $deviceId = trim($deviceId);
        if ($deviceId === '') {
            return null;
        }

        $attendanceDevice = $this->attendanceRegistry->registerHikvisionDevice($deviceId, [
            'deviceName' => $this->firstValue($meta, ['deviceName', 'device_name', 'model']),
            'model' => $this->firstValue($meta, ['model', 'deviceModel']),
        ]);

        if ($attendanceDevice === null) {
            return null;
        }

        $device = HikvisionDevice::query()->firstOrNew(['device_id' => $deviceId]);

        // Always refresh the cached link. A device deleted from the registry and
        // re-registered gets a new attendance row, so keeping the old id here
        // would leave every punch blocked as device_not_approved forever.
        $device->attendance_device_id = $attendanceDevice->id;

        if (! $device->exists) {
            $device->status = 'pending';
        }

        $device->fill(array_filter([
            'serial_no' => $this->firstValue($meta, ['serialNo', 'serial_no', 'deviceSerialNo']),
            'model' => $this->firstValue($meta, ['model', 'deviceModel']),
            'firmware' => $this->firstValue($meta, ['firmware', 'firmwareVersion']),
            'protocol_version' => $this->firstValue($meta, ['protocolVersion', 'protocol_version'])
                ?? config('hikvision.protocol_version'),
        ], static fn ($value) => $value !== null && $value !== ''));

        $device->last_seen_at = Carbon::now();
        $device->save();

        $fresh = $device->fresh();

        // The push registration payload carries no model, so ask the terminal for
        // its identity once per registration. Without a model the same-model
        // biometric propagation filter matches nothing.
        if ($fresh !== null && ($fresh->model === null || trim((string) $fresh->model) === '')) {
            app(HikvisionCommandQueue::class)->queueDeviceInfo($fresh);
        }

        return $fresh;
    }

    public function touch(HikvisionDevice $device, array $meta = []): void
    {
        $device->fill(array_filter([
            'serial_no' => $this->firstValue($meta, ['serialNo', 'serial_no']),
            'model' => $this->firstValue($meta, ['model', 'deviceModel']),
            'firmware' => $this->firstValue($meta, ['firmware', 'firmwareVersion']),
        ], static fn ($value) => $value !== null && $value !== ''));

        $device->last_seen_at = Carbon::now();
        $device->save();
    }

    /**
     * Store the identity a terminal reports over ISAPI (System/deviceInfo).
     * The model is written to the registry row *and* the attendance row: the
     * same-model biometric propagation filter reads the attendance row, so a
     * model captured only on the registry row would still leave it disabled.
     *
     * @param  array<string, mixed>  $info
     */
    public function recordDeviceInfo(HikvisionDevice $device, array $info): void
    {
        $model = $this->firstValue($info, ['model', 'deviceModel', 'productModel']);
        $firmware = $this->firstValue($info, ['firmwareVersion', 'firmware']);

        $attributes = array_filter([
            'model' => $model,
            'firmware' => $firmware,
        ], static fn ($value) => $value !== null && $value !== '');

        if ($attributes !== []) {
            $device->fill($attributes);
            $device->last_seen_at = Carbon::now();
            $device->save();
        }

        $attendance = $this->resolver->attendanceDevice($device);
        if ($attendance !== null && $model !== null && $model !== '') {
            $previous = trim((string) $attendance->model);

            // A hand-registered model that the terminal contradicts must not be
            // replaced silently: the replacement re-groups every same-model
            // biometric fan-out for this device, so record the disagreement.
            if ($previous !== '' && strcasecmp($previous, $model) !== 0) {
                Log::warning('hikvision.model_mismatch', [
                    'device_id' => $device->device_id,
                    'stored_model' => $previous,
                    'reported_model' => $model,
                    'stored_source' => $attendance->model_source,
                ]);
            }

            $attendance->model = $model;
            $attendance->model_source = 'reported';
            $attendance->save();
        }
    }

    public function markOnline(HikvisionDevice $device): void
    {
        $device->forceFill([
            'status' => 'registered',
            'last_seen_at' => Carbon::now(),
            'last_registered_at' => Carbon::now(),
        ])->save();
    }

    public function markLoggedOut(HikvisionDevice $device): void
    {
        $device->forceFill([
            'auth_challenge' => null,
            'auth_challenge_at' => null,
        ])->save();
    }

    public function refreshUserCount(HikvisionDevice $device): void
    {
        $count = $device->deviceUserCount();
        $attendance = $this->resolver->attendanceDevice($device);

        if ($attendance !== null) {
            $attendance->registered_users_count = $count;
            $attendance->save();
        }
    }

    public function approvedWithSector(HikvisionDevice $device): bool
    {
        $attendance = $this->resolver->attendanceDevice($device);

        return $attendance !== null
            && $attendance->status === 'approved'
            && (int) $attendance->sector_id > 0;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<string>  $keys
     */
    private function firstValue(array $meta, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($meta[$key]) && is_scalar($meta[$key]) && trim((string) $meta[$key]) !== '') {
                return trim((string) $meta[$key]);
            }
        }

        return null;
    }
}
