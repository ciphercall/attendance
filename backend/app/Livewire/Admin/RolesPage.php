<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\InteractsWithAccessControl;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolesPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public string $name = '';

    public array $permissionIds = [];

    /** Create form lives in a drawer with the permission matrix. */
    public bool $showFormDrawer = false;

    /** Row waiting for a delete confirmation. */
    public ?int $deletingId = null;

    #[Computed]
    public function permissions()
    {
        return Permission::query()->where('guard_name', 'web')->orderBy('name')->get();
    }

    /**
     * Permissions grouped by module (the first dotted segment), with the ids
     * the per-group "select all" toggle needs.
     *
     * @return array<int, array{key: string, label: string, ids: list<int>, items: array<int, array{id: int, name: string, action: string}>}>
     */
    #[Computed]
    public function permissionGroups(): array
    {
        return $this->permissions
            ->groupBy(fn (Permission $permission) => $this->moduleKey((string) $permission->name))
            ->map(fn (Collection $items, string $key) => [
                'key' => $key,
                'label' => $this->moduleLabel($key),
                'ids' => $items->map(fn (Permission $permission) => (int) $permission->id)->values()->all(),
                'items' => $items->map(fn (Permission $permission) => [
                    'id' => (int) $permission->id,
                    'name' => (string) $permission->name,
                    'action' => Str::afterLast((string) $permission->name, '.'),
                ])->values()->all(),
            ])
            ->sortKeys()
            ->values()
            ->all();
    }

    #[Computed]
    public function deletingRole(): ?Role
    {
        return $this->deletingId === null
            ? null
            : Role::query()->find($this->deletingId);
    }

    public function openCreateDrawer(): void
    {
        $this->authorizePermission('admin.roles.manage');

        $this->resetValidation();
        $this->showFormDrawer = true;
    }

    public function closeCreateDrawer(): void
    {
        $this->showFormDrawer = false;
    }

    /**
     * Toggle every permission of one module inside `$permissionIds`.
     *
     * @param  array<int, int|string>  $ids
     */
    public function toggleGroup(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $current = array_values(array_unique(array_map('intval', $this->permissionIds)));

        $allSelected = $ids !== [] && array_diff($ids, $current) === [];

        $this->permissionIds = $allSelected
            ? array_values(array_diff($current, $ids))
            : array_values(array_unique(array_merge($current, $ids)));
    }

    public function save(): void
    {
        $this->authorizePermission('admin.roles.manage');

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255', 'unique:roles,name'],
            'permissionIds' => ['array'],
            'permissionIds.*' => ['integer'],
        ]);

        foreach (['web', 'api'] as $guard) {
            $role = Role::query()->create([
                'name' => $validated['name'],
                'guard_name' => $guard,
            ]);

            if (! empty($validated['permissionIds'])) {
                $names = Permission::query()
                    ->where('guard_name', $guard)
                    ->whereIn('id', $validated['permissionIds'])
                    ->pluck('name');

                $role->syncPermissions($names);
            }
        }

        $this->reset(['name', 'permissionIds']);

        $this->showFormDrawer = false;
        $this->dispatch('toast', type: 'success', message: 'Role created.');
    }

    public function confirmRemove(int $id): void
    {
        $this->deletingId = $id;
    }

    public function cancelRemove(): void
    {
        $this->deletingId = null;
    }

    public function removeConfirmed(): void
    {
        if ($this->deletingId !== null) {
            $this->remove((int) $this->deletingId);
        }

        $this->deletingId = null;
    }

    public function remove(int $id): void
    {
        $this->authorizePermission('admin.roles.manage');
        $role = Role::query()->findOrFail($id);
        Role::query()->where('name', $role->name)->delete();

        $this->dispatch('toast', type: 'success', message: 'Role deleted.');
    }

    public function render()
    {
        return view('livewire.admin.roles-page', [
            'rows' => Role::query()->where('guard_name', 'web')->with('permissions')->latest()->paginate(20),
            'canManage' => $this->canPermission('admin.roles.manage'),
        ])->layout('layouts.app');
    }

    private function moduleKey(string $permission): string
    {
        $prefix = Str::before($permission, '.');

        return $prefix !== '' ? $prefix : 'general';
    }

    private function moduleLabel(string $key): string
    {
        return match ($key) {
            'zkteco' => 'ZKTeco',
            default => Str::headline($key),
        };
    }
}
