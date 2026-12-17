<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\InteractsWithAccessControl;
use App\Models\ErpSector;
use App\Models\User;
use App\Models\UserActivity;
use App\Services\Erp\SectorDisplayMap;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Permission\Models\Role;

class UsersPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public string $search = '';

    public string $name = '';

    public string $email = '';

    public string $password = '';

    /** @var list<int> */
    public array $roleIds = [];

    /** @var list<int> */
    public array $sectorIds = [];

    public bool $is_admin = false;

    public bool $is_super_admin = false;

    public bool $showEditModal = false;

    public ?int $editingId = null;

    public string $edit_name = '';

    public string $edit_email = '';

    public string $edit_password = '';

    /** @var list<int> */
    public array $edit_roleIds = [];

    /** @var list<int> */
    public array $edit_sectorIds = [];

    public bool $edit_is_admin = false;

    public bool $edit_is_super_admin = false;

    public string $edit_erp_user_id = '';

    public string $edit_employee_id = '';

    /** Create form lives in a modal instead of the old inline card. */
    public bool $showCreateModal = false;

    /** Read-only detail drawer. */
    public ?int $detailId = null;

    /** Row waiting for a delete confirmation. */
    public ?int $deletingId = null;

    #[Computed]
    public function roles(): Collection
    {
        return Role::query()->where('guard_name', 'web')->orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function sectors(): Collection
    {
        return ErpSector::query()->orderBy('name')->get(\App\Support\ErpSectorColumns::forSelect());
    }

    public function openCreateModal(): void
    {
        $this->authorizePermission('admin.users.manage');

        $this->resetValidation();
        $this->detailId = null;
        $this->showCreateModal = true;
    }

    public function closeCreateModal(): void
    {
        $this->showCreateModal = false;
    }

    public function save(): void
    {
        $this->authorizePermission('admin.users.manage');

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'roleIds' => ['array'],
            'roleIds.*' => ['integer'],
            'sectorIds' => ['array'],
            'sectorIds.*' => ['integer'],
            'is_admin' => ['boolean'],
            'is_super_admin' => ['boolean'],
        ]);

        $user = User::query()->create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'status' => true,
            'is_admin' => (bool) $this->is_admin,
            'is_super_admin' => (bool) $this->is_super_admin,
        ]);

        $this->syncRolesAcrossGuards($user, $this->roleIds);
        $this->syncSectors($user, $this->sectorIds);

        $this->reset(['name', 'email', 'password', 'roleIds', 'sectorIds', 'is_admin', 'is_super_admin']);

        $this->showCreateModal = false;
        $this->dispatch('toast', type: 'success', message: 'User created.');
    }

    public function edit(int $id): void
    {
        $this->authorizePermission('admin.users.manage');

        $user = User::query()->with(['roles', 'managedSectors'])->findOrFail($id);

        $this->editingId = $user->id;
        $this->edit_name = (string) $user->name;
        $this->edit_email = (string) $user->email;
        $this->edit_password = '';
        $this->edit_is_admin = (bool) $user->is_admin;
        $this->edit_is_super_admin = (bool) $user->is_super_admin;
        $this->edit_erp_user_id = $user->erp_user_id ? (string) $user->erp_user_id : '';
        $this->edit_employee_id = $user->employee_id ? (string) $user->employee_id : '';
        $this->edit_roleIds = $user->roles
            ->where('guard_name', 'web')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
        $this->edit_sectorIds = $user->managedSectors
            ->pluck('sector_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
        $this->showEditModal = true;
    }

    public function openDetail(int $id): void
    {
        $this->authorizePermission('admin.users.view');

        $this->showEditModal = false;
        $this->showCreateModal = false;
        $this->detailId = $id;
    }

    public function closeDrawer(): void
    {
        $this->detailId = null;
    }

    /**
     * Close the edit drawer without saving. Matches the `close` hook the
     * `x-ui.drawer` component calls for the X button and the Escape key.
     */
    public function cancel(): void
    {
        $this->showEditModal = false;
        $this->resetEditForm();
    }

    #[Computed]
    public function detailUser(): ?User
    {
        if ($this->detailId === null) {
            return null;
        }

        return User::query()
            ->with([
                'roles' => fn ($q) => $q->where('guard_name', 'web'),
                'managedSectors',
            ])
            ->find($this->detailId);
    }

    /**
     * Latest audit entries for the user shown in the detail drawer.
     */
    #[Computed]
    public function detailActivity(): Collection
    {
        if ($this->detailId === null) {
            return collect();
        }

        return UserActivity::query()
            ->where('user_id', $this->detailId)
            ->latest()
            ->limit(6)
            ->get(['id', 'user_id', 'action', 'subject_type', 'subject_id', 'created_at']);
    }

    #[Computed]
    public function deletingUser(): ?User
    {
        return $this->deletingId === null
            ? null
            : User::query()->find($this->deletingId);
    }

    public function update(): void
    {
        $this->authorizePermission('admin.users.manage');

        $user = User::query()->findOrFail((int) $this->editingId);

        $this->validate([
            'edit_name' => ['required', 'string', 'max:255'],
            'edit_email' => ['required', 'email', 'unique:users,email,'.$user->id],
            'edit_password' => ['nullable', 'string', 'min:6'],
            'edit_roleIds' => ['array'],
            'edit_roleIds.*' => ['integer'],
            'edit_sectorIds' => ['array'],
            'edit_sectorIds.*' => ['integer'],
            'edit_is_admin' => ['boolean'],
            'edit_is_super_admin' => ['boolean'],
            'edit_erp_user_id' => ['nullable', 'integer', 'min:1'],
            'edit_employee_id' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($user->id === auth()->id() && $user->is_super_admin && ! $this->edit_is_super_admin) {
            throw ValidationException::withMessages([
                'edit_is_super_admin' => 'You cannot remove the Super Admin flag from your own account.',
            ]);
        }

        $user->name = trim($this->edit_name);
        $user->email = trim(strtolower($this->edit_email));
        $user->is_admin = $this->edit_is_admin;
        $user->is_super_admin = $this->edit_is_super_admin;
        $user->erp_user_id = trim($this->edit_erp_user_id) !== '' ? (int) $this->edit_erp_user_id : null;
        $user->employee_id = trim($this->edit_employee_id) !== '' ? (int) $this->edit_employee_id : null;

        if (trim($this->edit_password) !== '') {
            $user->password = Hash::make($this->edit_password);
        }

        $user->save();

        $this->syncRolesAcrossGuards($user, $this->edit_roleIds);
        $this->syncSectors($user, $this->edit_sectorIds);

        $this->showEditModal = false;
        $this->resetEditForm();

        $this->dispatch('toast', type: 'success', message: 'User updated.');
    }

    public function toggleStatus(int $id): void
    {
        $this->authorizePermission('admin.users.manage');
        $user = User::query()->findOrFail($id);

        if ($user->is_super_admin || $user->id === auth()->id()) {
            return;
        }

        $user->update(['status' => ! $user->status]);

        $this->dispatch(
            'toast',
            type: 'success',
            message: $user->status ? 'User activated.' : 'User deactivated.',
        );
    }

    public function confirmDelete(int $id): void
    {
        $this->deletingId = $id;
    }

    public function cancelDelete(): void
    {
        $this->deletingId = null;
    }

    public function deleteConfirmed(): void
    {
        if ($this->deletingId !== null) {
            $this->remove((int) $this->deletingId);
        }

        $this->deletingId = null;
    }

    public function remove(int $id): void
    {
        $this->authorizePermission('admin.users.manage');
        $user = User::query()->findOrFail($id);

        if ($user->is_super_admin || $user->id === auth()->id()) {
            return;
        }

        $user->managedSectors()->delete();
        $user->delete();

        $this->dispatch('toast', type: 'success', message: 'User deleted.');
    }

    public function render()
    {
        $query = User::query()
            ->with([
                'roles' => fn ($q) => $q->where('guard_name', 'web'),
                'managedSectors',
            ])
            ->latest();

        if ($this->search !== '') {
            $query->where(fn ($q) => $q
                ->where('name', 'like', '%'.$this->search.'%')
                ->orWhere('email', 'like', '%'.$this->search.'%'));
        }

        return view('livewire.admin.users-page', [
            'rows' => $query->paginate(15),
            'canManage' => $this->canPermission('admin.users.manage'),
            // KPI strip: whole directory, not the filtered page.
            'stats' => [
                'total' => User::query()->count(),
                'admins' => User::query()->where('is_admin', true)->count(),
                'super_admins' => User::query()->where('is_super_admin', true)->count(),
                'unassigned_sectors' => User::query()->whereDoesntHave('managedSectors')->count(),
            ],
            // Managed-sector cells and pickers share one `Name (code)` label so a
            // missing code shows the name alone, never the raw sector id.
            'sectorNames' => app(SectorDisplayMap::class)->labels(
                $this->sectors->map(fn (ErpSector $sector) => [
                    'id' => (int) $sector->id,
                    'name' => (string) $sector->name,
                    'sectorCode' => $sector->sector_code,
                ])->all()
            ),
        ])->layout('layouts.app');
    }

    private function syncRolesAcrossGuards(User $user, array $roleIds): void
    {
        $names = Role::query()
            ->where('guard_name', 'web')
            ->whereIn('id', array_map('intval', $roleIds))
            ->pluck('name');

        // Roles are stored once per guard (web + api) under the same name.
        $roles = Role::query()->whereIn('name', $names)->get();

        $user->syncRoles($roles);
    }

    private function syncSectors(User $user, array $sectorIds): void
    {
        $ids = collect($sectorIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $user->managedSectors()->delete();

        foreach ($ids as $sectorId) {
            $user->managedSectors()->create(['sector_id' => $sectorId]);
        }
    }

    private function resetEditForm(): void
    {
        $this->reset([
            'editingId',
            'edit_name',
            'edit_email',
            'edit_password',
            'edit_roleIds',
            'edit_sectorIds',
            'edit_is_admin',
            'edit_is_super_admin',
            'edit_erp_user_id',
            'edit_employee_id',
        ]);
    }
}
