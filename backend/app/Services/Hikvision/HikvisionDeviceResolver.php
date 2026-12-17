<?php

namespace App\Services\Hikvision;

use App\Models\AttendanceDevice;
use App\Models\HikvisionDevice;

/**
 * The physical terminal is identified by its serial/devid string. The
 * hikvision_devices.attendance_device_id column is only a cache of that
 * relationship, so a stale pointer (device deleted then re-registered) must
 * never be able to hide a device from ingestion or from the sync layer.
 */
class HikvisionDeviceResolver
{
    /** @var array<int, ?HikvisionDevice> */
    private array $byAttendanceId = [];

    /** @var array<int, ?AttendanceDevice> */
    private array $attendanceCache = [];

    private bool $healedForAttendance = false;

    private bool $healedForHikvision = false;

    /** True when the last forAttendanceDevice() call rewrote the pointer. */
    public function healedOnForAttendanceDevice(): bool
    {
        return $this->healedForAttendance;
    }

    /** True when the last attendanceDevice() call rewrote the pointer. */
    public function healedOnAttendanceDevice(): bool
    {
        return $this->healedForHikvision;
    }

    public function forAttendanceDevice(AttendanceDevice $device): ?HikvisionDevice
    {
        $this->healedForAttendance = false;

        if ($device->device_type !== 'hikvision') {
            return null;
        }

        $id = (int) $device->id;
        if (array_key_exists($id, $this->byAttendanceId)) {
            return $this->byAttendanceId[$id];
        }

        $hikvision = HikvisionDevice::query()
            ->where('attendance_device_id', $id)
            ->first();

        if ($hikvision === null) {
            foreach ($this->identifiers($device) as $identifier) {
                $hikvision = HikvisionDevice::query()
                    ->where(function ($query) use ($identifier): void {
                        $query->where('device_id', $identifier)
                            ->orWhere('serial_no', $identifier);
                    })
                    ->first();

                if ($hikvision !== null) {
                    $this->healedForAttendance = (int) $hikvision->attendance_device_id !== $id;
                    $hikvision->forceFill(['attendance_device_id' => $id])->save();
                    break;
                }
            }
        }

        return $this->byAttendanceId[$id] = $hikvision;
    }

    public function attendanceDevice(HikvisionDevice $device): ?AttendanceDevice
    {
        $this->healedForHikvision = false;

        $id = (int) $device->attendance_device_id;

        if ($id > 0) {
            if (! array_key_exists($id, $this->attendanceCache)) {
                $this->attendanceCache[$id] = AttendanceDevice::query()->find($id);
            }

            if ($this->attendanceCache[$id] !== null) {
                return $this->attendanceCache[$id];
            }
        }

        foreach ($this->identifiers($device) as $identifier) {
            $attendance = AttendanceDevice::query()
                ->where('device_type', 'hikvision')
                ->where(function ($query) use ($identifier): void {
                    $query->where('device_identifier', $identifier)
                        ->orWhere('device_sn', $identifier);
                })
                ->orderByRaw("case when status = 'approved' then 0 else 1 end")
                ->orderBy('id')
                ->first();

            if ($attendance === null) {
                continue;
            }

            if ((int) $device->attendance_device_id !== (int) $attendance->id) {
                $this->healedForHikvision = true;
                $device->forceFill(['attendance_device_id' => $attendance->id])->save();
            }

            $device->setRelation('attendanceDevice', $attendance);
            $this->attendanceCache[(int) $attendance->id] = $attendance;

            return $attendance;
        }

        return null;
    }

    public function forget(): void
    {
        $this->byAttendanceId = [];
        $this->attendanceCache = [];
    }

    /**
     * @return list<string>
     */
    private function identifiers(object $device): array
    {
        $values = [
            (string) ($device->device_identifier ?? ''),
            (string) ($device->device_sn ?? ''),
            (string) ($device->device_id ?? ''),
        ];

        return array_values(array_unique(array_filter(
            array_map('trim', $values),
            static fn (string $value): bool => $value !== ''
        )));
    }
}
