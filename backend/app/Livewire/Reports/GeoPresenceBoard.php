<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Services\Reports\GeoPresenceQuery;
use Livewire\Component;

class GeoPresenceBoard extends Component
{
    use InteractsWithAccessControl;

    public function selectEmployee(int $employeeId, string $label): void
    {
        $this->authorizePermission('reports.geo.view');
        $this->dispatch('geo-select-employee', employeeId: $employeeId, label: $label);
    }

    public function render()
    {
        $this->authorizePermission('reports.geo.view');

        return view('livewire.reports.geo-presence-board', [
            'presence' => app(GeoPresenceQuery::class)->classify(),
        ]);
    }
}
