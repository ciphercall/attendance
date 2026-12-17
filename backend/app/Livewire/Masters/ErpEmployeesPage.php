<?php

namespace App\Livewire\Masters;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Livewire\Masters\Concerns\InteractsWithMasterRecords;
use App\Models\DeviceUserSyncState;
use App\Models\ErpEmployee;
use Illuminate\Contracts\Database\Query\Builder;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Read-only view of `erp_employees`, the directory the mobile app resolves
 * against.
 *
 * The primary key here is `erp_employee_id`, not `id`, and it does not
 * increment — so the table is keyed and paginated on the real column rather
 * than letting the framework assume an `id`.
 */
class ErpEmployeesPage extends Component
{
    use InteractsWithAccessControl;
    use InteractsWithMasterRecords;
    use WithPagination;

    public function mount(): void
    {
        $this->authorizePermission('masters.view');
    }

    public function masterQuery(): Builder
    {
        return ErpEmployee::query()->with(['sector', 'department', 'designation']);
    }

    public function searchColumns(): array
    {
        return ['name', 'emp_id', 'erp_sectors.name', 'erp_departments.name', 'erp_designations.name'];
    }

    public function sortableColumns(): array
    {
        return ['name', 'emp_id', 'erp_sectors.name', 'synced_at'];
    }

    public function render()
    {
        $this->authorizePermission('masters.view');

        $rows = $this->applySearchAndSort($this->masterQuery())
            ->orderBy('name')
            ->paginate(25);

        return view('livewire.masters.erp-employees-page', [
            'rows' => $rows,
            'deviceSync' => $this->deviceSyncCounts($rows),
            'total' => ErpEmployee::query()->count(),
            'withoutPin' => ErpEmployee::query()
                ->whereNull('pin')
                ->orWhere('pin', 0)
                ->count(),
            'withoutSector' => ErpEmployee::query()->whereNull('sector_id')->count(),
        ])->layout('layouts.app', ['title' => 'Master Data · ERP Employees']);
    }

    /**
     * Devices each employee on the current page is registered on, so the grid
     * can show it without a per-row query.
     *
     * @return array<int, array{devices: int, synced: int, failed: int}>
     */
    private function deviceSyncCounts($rows): array
    {
        $ids = $rows->pluck('erp_employee_id')->map(fn ($id): int => (int) $id)->all();
        if ($ids === []) {
            return [];
        }

        return DeviceUserSyncState::query()
            ->whereIn('employee_id', $ids)
            ->selectRaw('employee_id, count(*) as devices, sum(case when last_status = ? then 1 else 0 end) as synced, sum(case when last_status = ? then 1 else 0 end) as failed', ['queued', 'failed'])
            ->groupBy('employee_id')
            ->get()
            ->mapWithKeys(fn ($row): array => [
                (int) $row->employee_id => [
                    'devices' => (int) $row->devices,
                    'synced' => (int) $row->synced,
                    'failed' => (int) $row->failed,
                ],
            ])
            ->all();
    }
}