<?php

namespace App\Livewire\MachinesAttendance;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceSupervisorAssignment;
use App\Services\Erp\ErpApiClient;
use App\Services\Erp\SectorDisplayMap;
use Livewire\Component;
use Livewire\WithPagination;

class AttendanceSupervisorsPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public int $sector_id = 0;

    public int $leader_employee_id = 0;

    public array $subordinate_employee_ids = [];

    public string $subordinateInput = '';

    public function addSubordinate(): void
    {
        $id = (int) trim($this->subordinateInput);
        if ($id > 0 && ! in_array($id, $this->subordinate_employee_ids, true)) {
            $this->subordinate_employee_ids[] = $id;
        }
        $this->subordinateInput = '';
    }

    public function save(): void
    {
        $this->authorizePermission('attendance.supervisors.manage');

        $validated = $this->validate([
            'sector_id' => ['required', 'integer', 'min:1'],
            'leader_employee_id' => ['required', 'integer', 'min:1'],
            'subordinate_employee_ids' => ['required', 'array', 'min:1'],
        ]);

        $this->accessControl()->assertSectorAccess((int) $validated['sector_id']);

        foreach ($validated['subordinate_employee_ids'] as $subordinateId) {
            AttendanceSupervisorAssignment::query()->create([
                'sector_id' => $validated['sector_id'],
                'leader_employee_id' => $validated['leader_employee_id'],
                'subordinate_employee_id' => (int) $subordinateId,
                'is_active' => true,
            ]);
        }

        $this->reset(['sector_id', 'leader_employee_id', 'subordinate_employee_ids', 'subordinateInput']);
    }

    public function toggle(int $id): void
    {
        $this->authorizePermission('attendance.supervisors.manage');
        $row = $this->scopedAssignments()->whereKey($id)->firstOrFail();
        $row->update(['is_active' => ! $row->is_active]);
    }

    public function remove(int $id): void
    {
        $this->authorizePermission('attendance.supervisors.manage');
        $this->scopedAssignments()->whereKey($id)->delete();
    }

    protected function scopedAssignments()
    {
        return $this->accessControl()->applySectorScope(AttendanceSupervisorAssignment::query());
    }

    public function render()
    {
        $rows = $this->scopedAssignments()->latest()->paginate(20);
        $sectors = app(ErpApiClient::class)->getApprovedSectors();

        return view('livewire.machines-attendance.attendance-supervisors-page', [
            'rows' => $rows,
            'canManage' => $this->canPermission('attendance.supervisors.manage'),
            'sectors' => $sectors,
            'sectorLabels' => app(SectorDisplayMap::class)->build(
                $sectors,
                $rows->getCollection()->pluck('sector_id')->all()
            ),
        ])->layout('layouts.app');
    }
}
