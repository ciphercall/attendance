<?php

namespace App\Livewire\MachinesAttendance;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\AttendanceRequest;
use App\Models\ErpEmployee;
use App\Services\Erp\SectorDisplayMap;
use Illuminate\Support\Carbon;
use Livewire\Component;

/**
 * Read-only employee attendance page, the deep-link target for the PCNS
 * `{app}.employee.absent` notification. It reads the local mirror
 * (`erp_employees` + the `new_attendance_requests` attendance days) and never
 * calls HRM, so the link works even when the ERP bridge is down.
 */
class EmployeeAttendanceDetailPage extends Component
{
    use InteractsWithAccessControl;

    public int $employeeId;

    public function mount(int $employee): void
    {
        $this->employeeId = $employee;
    }

    public function render()
    {
        $row = $this->accessControl()
            ->applySectorScope(ErpEmployee::query(), 'sector_id')
            ->where('erp_employee_id', $this->employeeId)
            ->first();

        abort_if($row === null, 404);

        $from = now()->subDays(29)->toDateString();
        $days = AttendanceRequest::query()
            ->where('employee_id', $row->erp_employee_id)
            ->whereDate('request_date', '>=', $from)
            ->orderByDesc('request_date')
            ->limit(60)
            ->get();

        $sectorLabels = app(SectorDisplayMap::class)->labels([], [$row->sector_id]);
        $today = now()->toDateString();
        $todayRow = $days->first(static fn ($day) => Carbon::parse($day->request_date)->toDateString() === $today);

        return view('livewire.machines-attendance.employee-attendance-detail-page', [
            'employeeRow' => $row,
            'days' => $days,
            'sectorLabel' => $row->sector_id ? ($sectorLabels[(int) $row->sector_id] ?? null) : null,
            'presentToday' => $todayRow !== null && strtolower((string) $todayRow->status) !== 'rejected',
        ])->layout('layouts.app');
    }
}
