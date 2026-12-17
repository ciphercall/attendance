<?php

namespace App\Livewire\Masters;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Livewire\Masters\Concerns\InteractsWithMasterRecords;
use App\Models\ErpSector;
use Illuminate\Contracts\Database\Query\Builder;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Read-only view of `erp_sectors`, mirrored from the ERP's approved sector list.
 *
 * Distinct from `mkt_sectors`: those carry the marketing org hierarchy from
 * Sales, these are the HR sectors employees are actually assigned to. An
 * employee's `sector_id` points here, not at a marketing sector.
 */
class ErpSectorsPage extends Component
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
        return ErpSector::query()->withCount('employees');
    }

    public function searchColumns(): array
    {
        $columns = ['name'];

        if (\App\Support\ErpSectorColumns::hasSectorCode()) {
            $columns[] = 'sector_code';
        }

        return $columns;
    }

    public function sortableColumns(): array
    {
        $columns = ['name'];

        if (\App\Support\ErpSectorColumns::hasSectorCode()) {
            $columns[] = 'sector_code';
        }

        return [...$columns, 'employees_count', 'synced_at'];
    }

    public function render()
    {
        $this->authorizePermission('masters.view');

        return view('livewire.masters.erp-sectors-page', [
            'rows' => $this->applySearchAndSort($this->masterQuery())
                ->orderBy('name')
                ->paginate(25),
            'total' => ErpSector::query()->count(),
            'farms' => ErpSector::query()->where('is_farm', true)->count(),
            'emptySectors' => ErpSector::query()->doesntHave('employees')->count(),
        ])->layout('layouts.app', ['title' => 'Master Data · ERP Sectors']);
    }
}