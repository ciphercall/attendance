<?php

namespace App\Livewire\Masters;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Livewire\Masters\Concerns\InteractsWithMasterRecords;
use App\Models\ErpDepartment;
use Illuminate\Contracts\Database\Query\Builder;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Read-only view of `erp_departments`.
 *
 * A designation belongs to a department optionally — `department_id` is
 * nullable with `nullOnDelete` — so the designations column shows an explicit
 * "none" state rather than a bare zero.
 */
class ErpDepartmentsPage extends Component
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
        return ErpDepartment::query()->withCount('designations');
    }

    public function searchColumns(): array
    {
        return ['name'];
    }

    public function sortableColumns(): array
    {
        return ['name', 'designations_count', 'synced_at'];
    }

    public function render()
    {
        $this->authorizePermission('masters.view');

        return view('livewire.masters.erp-departments-page', [
            'rows' => $this->applySearchAndSort($this->masterQuery())
                ->orderBy('name')
                ->paginate(25),
            'total' => ErpDepartment::query()->count(),
            'empty' => ErpDepartment::query()->doesntHave('designations')->count(),
        ])->layout('layouts.app', ['title' => 'Master Data · ERP Departments']);
    }
}