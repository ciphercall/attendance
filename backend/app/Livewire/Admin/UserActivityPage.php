<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\UserActivity;
use Livewire\Component;
use Livewire\WithPagination;

class UserActivityPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public function clearAll(): void
    {
        $this->authorizePermission('admin.user_activity.view');
        UserActivity::query()->delete();
    }

    public function render()
    {
        return view('livewire.admin.user-activity-page', [
            'rows' => UserActivity::query()->latest()->paginate(20),
        ])->layout('layouts.app');
    }
}
