<?php

namespace App\Services\Devices\Adapters;

use App\Models\AttendanceDevice;

/**
 * The de-facto contract the two concrete adapters already implement. Not used
 * for container binding — DeviceUserSyncService keeps its concrete injection —
 * but it keeps the read/write capabilities symmetrical and documents what a
 * new vendor must provide.
 */
interface DeviceUserSyncAdapter
{
    public function push(AttendanceDevice $device, int $employeeId, string $name): bool;

    public function delete(AttendanceDevice $device, int $employeeId): bool;

    /**
     * Ask the device to report its user list (and, where supported, its
     * biometric templates) back over the command channel.
     */
    public function query(AttendanceDevice $device): bool;

    /**
     * Ask the device to report the biometric templates it holds.
     */
    public function requestBiometrics(AttendanceDevice $device, ?int $employeeId = null): bool;
}
