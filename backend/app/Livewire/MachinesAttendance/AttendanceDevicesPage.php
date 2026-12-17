<?php

namespace App\Livewire\MachinesAttendance;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceDevice;
use App\Models\HikvisionDeviceCommand;
use App\Services\AttendanceDeviceRegistryService;
use App\Services\Erp\ErpApiClient;
use App\Services\Erp\ErpRequestTokenResolver;
use App\Services\Devices\DeviceLifecycleService;
use App\Services\Erp\SectorDisplayMap;
use App\Services\Hikvision\HikvisionDeviceResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithPagination;

class AttendanceDevicesPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public bool $showApproveModal = false;

    public ?int $approveDeviceId = null;

    public int $approveSectorId = 0;

    public string $sectorStatus = 'ok';

    /** Device shown in the detail drawer (null = closed). */
    public ?int $detailId = null;

    public function openApprove(int $id): void
    {
        $this->authorizePermission('attendance.devices.approve');
        $this->approveDeviceId = $id;
        $this->approveSectorId = 0;
        $this->showApproveModal = true;
    }

    public function closeApproveModal(): void
    {
        $this->reset(['showApproveModal', 'approveDeviceId', 'approveSectorId']);
    }

    /**
     * Open the read-only detail drawer for one device. Uses the same sector
     * scope as the row actions so out-of-scope devices never open.
     */
    public function openDetail(int $id): void
    {
        $device = $this->scopedDevices()->findOrFail($id);

        $this->detailId = (int) $device->id;
    }

    public function closeDrawer(): void
    {
        $this->detailId = null;
    }

    public function confirmApprove(): void
    {
        $this->authorizePermission('attendance.devices.approve');
        $erpSessionToken = app(ErpRequestTokenResolver::class)->resolve(request());
        $resolvedToken = is_string($erpSessionToken) && trim($erpSessionToken) !== ''
            ? trim($erpSessionToken)
            : null;
        $this->accessControl()->assertSectorAccess($this->approveSectorId, Auth::user(), $erpSessionToken);
        if (app(ErpApiClient::class)->isEnabled()) {
            $allowedSectors = app(ErpApiClient::class)->getApprovedSectorsWithTokenCached($resolvedToken);
            if (! $allowedSectors->contains('id', $this->approveSectorId)) {
                throw new AuthorizationException('Invalid sector selected.');
            }
        }

        $device = $this->scopedDevices()->whereKey($this->approveDeviceId)->firstOrFail();
        app(AttendanceDeviceRegistryService::class)->approve($device, Auth::user(), $this->approveSectorId, $erpSessionToken);

        $this->reset(['showApproveModal', 'approveDeviceId', 'approveSectorId']);

        $this->dispatch('toast', type: 'success', message: 'Device approved for the selected sector.');
    }

    public function reject(int $id): void
    {
        $this->authorizePermission('attendance.devices.approve');
        $this->scopedDevices()->whereKey($id)->firstOrFail()->update(['status' => 'rejected']);

        $this->dispatch('toast', type: 'success', message: 'Device rejected.');
    }

    public function remove(int $id): void
    {
        $this->authorizePermission('attendance.devices.approve');
        $device = $this->scopedDevices()->whereKey($id)->firstOrFail();

        app(DeviceLifecycleService::class)->remove($device);

        $this->dispatch('toast', type: 'success', message: 'Device registration removed.');
    }

    protected function scopedDevices()
    {
        return $this->accessControl()->applySectorScope(AttendanceDevice::query());
    }

    public function render()
    {
        $erpApi = app(ErpApiClient::class);
        $erpEnabled = $erpApi->isEnabled();
        $erpSessionToken = app(ErpRequestTokenResolver::class)->resolve(request());
        $resolvedToken = is_string($erpSessionToken) && trim($erpSessionToken) !== ''
            ? trim($erpSessionToken)
            : null;
        $sectors = collect();
        $this->sectorStatus = 'ok';

        if (! $erpEnabled) {
            $this->sectorStatus = 'disabled';
        } else {
            $sectors = $erpApi->getApprovedSectorsWithTokenCached($resolvedToken);
            if ($sectors->isEmpty()) {
                $this->sectorStatus = 'fetch_failed';
            }
        }

        $rows = $this->scopedDevices()->latest()->paginate(20);

        $detail = null;
        if ($this->detailId !== null) {
            $detail = $this->scopedDevices()->find($this->detailId);
            if ($detail === null) {
                // The device disappeared between open and refresh (poll/delete).
                $this->detailId = null;
            }
        }

        $sectorIds = $rows->getCollection()->pluck('sector_id')->all();
        if ($detail !== null) {
            $sectorIds[] = $detail->sector_id;
        }

        $hikvisionProfile = null;
        $hikvisionPendingCommands = 0;
        if ($detail !== null && $detail->device_type === 'hikvision') {
            $hikvisionProfile = app(HikvisionDeviceResolver::class)->forAttendanceDevice($detail);

            if ($hikvisionProfile !== null) {
                $hikvisionPendingCommands = HikvisionDeviceCommand::query()
                    ->where('device_id', $hikvisionProfile->device_id)
                    ->whereIn('status', ['pending', 'sent'])
                    ->count();
            }
        }

        return view('livewire.machines-attendance.attendance-devices-page', [
            'rows' => $rows,
            'canApprove' => $this->canPermission('attendance.devices.approve'),
            'sectors' => $sectors,
            'sectorLabels' => app(SectorDisplayMap::class)->build($sectors, $sectorIds),
            'totals' => $this->buildStatusTotals(),
            'detail' => $detail,
            'hikvisionProfile' => $hikvisionProfile,
            'hikvisionPendingCommands' => $hikvisionPendingCommands,
            'erpEnabled' => $erpEnabled,
            'sectorStatus' => $this->sectorStatus,
        ])->layout('layouts.app');
    }

    /**
     * Status totals for the KPI strip, from the same ACL-scoped device query as
     * the grid so the counters always match the table.
     *
     * @return array{total: int, approved: int, pending: int, rejected: int}
     */
    protected function buildStatusTotals(): array
    {
        $counts = $this->scopedDevices()
            ->reorder()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'total' => (int) collect($counts)->sum(),
            'approved' => (int) ($counts['approved'] ?? 0),
            'pending' => (int) ($counts['pending'] ?? 0),
            'rejected' => (int) ($counts['rejected'] ?? 0),
        ];
    }

}
