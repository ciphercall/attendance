<?php

namespace App\Livewire\Masters;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Livewire\Masters\Concerns\InteractsWithMasterRecords;
use App\Models\ErpDesignation;
use Illuminate\Contracts\Database\Query\Builder;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Read-only view of `erp_designations`.
 *
 * `department_id` is nullable, so a designation can outlive its department.
 * The table says so explicitly rather than showing a blank cell that reads
 * like missing data.
 */
class ErpDesignationsPage extends Component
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
        return ErpDesignation::query()
            ->leftJoin('erp_departments', 'erp_departments.id', '=', 'erp_designations.department_id')
            ->select('erp_designations.*')
            ->with('department')
            ->withCount('employees');
    }

    public function searchColumns(): array
    {
        return ['erp_designations.name', 'erp_departments.name'];
    }

    protected function resolveSortColumn(string $column): string
    {
        return $column === 'name' ? 'erp_designations.name' : $column;
    }

    public function sortableColumns(): array
    {
        return ['name', 'employees_count', 'synced_at'];
    }

    public function render()
    {
        $this->authorizePermission('masters.view');

        return view('livewire.masters.erp-designations-page', [
            'rows' => $this->applySearchAndSort($this->masterQuery())
                ->orderBy('name')
                ->paginate(25),
            'total' => ErpDesignation::query()->count(),
            'orphaned' => ErpDesignation::query()->whereNull('department_id')->count(),
        ])->layout('layouts.app', ['title' => 'Master Data · ERP Designations']);
    }
}