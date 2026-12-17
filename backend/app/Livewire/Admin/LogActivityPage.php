<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\LogActivity;
use Livewire\Component;
use Livewire\WithPagination;

class LogActivityPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public function clearAll(): void
    {
        $this->authorizePermission('admin.log_activity.view');
        LogActivity::query()->delete();
    }

    public function render()
    {
        return view('livewire.admin.log-activity-page', [
            'rows' => LogActivity::query()->latest()->paginate(20),
        ])->layout('layouts.app');
    }
}
