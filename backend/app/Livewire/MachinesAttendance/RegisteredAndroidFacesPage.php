<?php

namespace App\Livewire\MachinesAttendance;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceDevice;
use App\Services\Erp\SectorDisplayMap;
use Livewire\Component;
use Livewire\WithPagination;

class RegisteredAndroidFacesPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public function render()
    {
        $query = $this->accessControl()->applySectorScope(
            AttendanceDevice::query()->where('device_type', 'android')
        );

        $rows = $query->latest()->paginate(20);

        return view('livewire.machines-attendance.registered-android-faces-page', [
            'rows' => $rows,
            'sectorLabels' => app(SectorDisplayMap::class)->build(
                [],
                $rows->getCollection()->pluck('sector_id')->all()
            ),
        ])->layout('layouts.app');
    }
}
