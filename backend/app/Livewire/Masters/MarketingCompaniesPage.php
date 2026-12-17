<?php

namespace App\Livewire\Masters;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Livewire\Masters\Concerns\InteractsWithMasterRecords;
use App\Models\Marketing\MktCompany;
use Illuminate\Contracts\Database\Query\Builder;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Read-only view of `mkt_companies`, the curated Bangladesh feed and
 * chicks master the mobile forms pick from.
 *
 * Like the ERP master pages this is a view over records another process
 * writes — the seeder loads the curated sheet and `marketing:sync-companies`
 * fills gaps from Sales — so there are no create/edit/delete routes here.
 * A curated row always wins over the same name upstream, which is why the
 * source column matters: it tells an admin which rows a sync may ever
 * touch (it may only add, never overwrite).
 */
class MarketingCompaniesPage extends Component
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
        return MktCompany::query();
    }

    public function searchColumns(): array
    {
        return ['name', 'brand'];
    }

    public function sortableColumns(): array
    {
        return ['name', 'category', 'source', 'synced_at'];
    }

    public function render()
    {
        $this->authorizePermission('masters.view');

        $total = MktCompany::query()->count();
        $inactive = MktCompany::query()->where('is_active', false)->count();

        return view('livewire.masters.marketing-companies-page', [
            'rows' => $this->applySearchAndSort($this->masterQuery())
                ->orderBy('name')
                ->paginate(25),
            'total' => $total,
            'feedOnly' => MktCompany::query()->where('category', 'feed')->count(),
            'chicksOnly' => MktCompany::query()->where('category', 'chicks')->count(),
            'both' => MktCompany::query()->where('category', 'both')->count(),
            'curated' => MktCompany::query()->where('source', 'manual')->count(),
            'fromSales' => MktCompany::query()->where('source', 'sales')->count(),
            'inactive' => $inactive,
        ])->layout('layouts.app', ['title' => 'Master Data · Companies']);
    }
}
