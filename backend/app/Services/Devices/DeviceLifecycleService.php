<?php

namespace App\Services\Devices;

use App\Models\AttendanceDevice;
use App\Models\DeviceUserSyncState;

/**
 * Removing a device from the Attendance Devices page must not lose the
 * terminal's identity. The registry row is soft-deleted so the next first
 * contact restores the same id, and every child row keyed by that id keeps
 * pointing at a row that still exists.
 */
class DeviceLifecycleService
{
    public function remove(AttendanceDevice $device): void
    {
        DeviceUserSyncState::query()
            ->where('attendance_device_id', $device->id)
            ->delete();

        $device->delete();
    }
}
