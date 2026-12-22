<?php

namespace App\Livewire\MachinesAttendance;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceDevice;
use App\Models\HikvisionDeviceCommand;
use App\Pcns\Events as PcnsEvents;
use App\Services\Erp\SectorDisplayMap;
use App\Services\Hikvision\HikvisionDeviceResolver;
use Livewire\Component;

/**
 * Read-only device page. It exists as the deep-link target for the PCNS
 * `{app}.device.offline` notification: the hub's route registry only accepts
 * `url_pattern`s containing `{id}`, and the device list page has none. The
 * sector scope is the same one AttendanceDevicesPage applies, so a link can
 * never open a device the user could not already see in the list.
 */
class AttendanceDeviceDetailPage extends Component
{
    use InteractsWithAccessControl;

    public int $deviceId;

    public function mount(int $device): void
    {
        $this->deviceId = $device;
    }

    public function render()
    {
        $row = $this->accessControl()
            ->applySectorScope(AttendanceDevice::query())
            ->with('hikvisionDevice')
            ->find($this->deviceId);

        abort_if($row === null, 404);

        $presenceRow = (object) [
            'id' => $row->id,
            'device_type' => $row->device_type,
            'device_sn' => $row->device_sn,
        ];
        $lastSeen = PcnsEvents::lastSeenFor($presenceRow);
        $online = PcnsEvents::deviceOnline($presenceRow, $lastSeen);

        $hikvisionProfile = null;
        $hikvisionPendingCommands = 0;
        if ($row->device_type === 'hikvision') {
            $hikvisionProfile = app(HikvisionDeviceResolver::class)->forAttendanceDevice($row);
            if ($hikvisionProfile !== null) {
                $hikvisionPendingCommands = HikvisionDeviceCommand::query()
                    ->where('device_id', $hikvisionProfile->device_id)
                    ->whereIn('status', ['pending', 'sent'])
                    ->count();
            }
        }

        $sectorLabels = app(SectorDisplayMap::class)->labels([], [$row->sector_id]);

        return view('livewire.machines-attendance.attendance-device-detail-page', [
            'deviceRow' => $row,
            'online' => $online,
            'lastSeen' => $lastSeen,
            'sectorLabel' => $row->sector_id ? ($sectorLabels[(int) $row->sector_id] ?? null) : null,
            'hikvisionProfile' => $hikvisionProfile,
            'hikvisionPendingCommands' => $hikvisionPendingCommands,
        ])->layout('layouts.app');
    }
}
