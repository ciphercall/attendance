<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\InteractsWithAccessControl;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Permission\Models\Permission;

class PermissionsPage extends Component
{
    use InteractsWithAccessControl;
    use WithPagination;

    public string $name = '';

    /** Add form lives in a modal. */
    public bool $showCreateModal = false;

    /** Row waiting for a delete confirmation. */
    public ?int $deletingId = null;

    /**
     * Every web-guard permission counted per module (first dotted segment).
     *
     * @return array<int, array{key: string, label: string, total: int}>
     */
    #[Computed]
    public function moduleSummary(): array
    {
        return Permission::query()
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->pluck('name')
            ->groupBy(fn (string $name) => $this->moduleKey($name))
            ->map(fn (Collection $names, string $key) => [
                'key' => $key,
                'label' => $this->moduleLabel($key),
                'total' => $names->count(),
            ])
            ->sortKeys()
            ->values()
            ->all();
    }

    public function openCreateModal(): void
    {
        $this->authorizePermission('admin.permissions.manage');

        $this->resetValidation();
        $this->showCreateModal = true;
    }

    #[Computed]
    public function deletingPermission(): ?Permission
    {
        return $this->deletingId === null
            ? null
            : Permission::query()->find($this->deletingId);
    }

    public function closeCreateModal(): void
    {
        $this->showCreateModal = false;
    }

    public function save(): void
    {
        $this->authorizePermission('admin.permissions.manage');

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        foreach (['web', 'api'] as $guard) {
            Permission::query()->firstOrCreate([
                'name' => $validated['name'],
                'guard_name' => $guard,
            ]);
        }

        $this->reset('name');

        $this->showCreateModal = false;
        $this->dispatch('toast', type: 'success', message: 'Permission added.');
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
        $this->authorizePermission('admin.permissions.manage');
        $permission = Permission::query()->findOrFail($id);
        Permission::query()->where('name', $permission->name)->delete();

        $this->dispatch('toast', type: 'success', message: 'Permission deleted.');
    }

    public function render()
    {
        $rows = Permission::query()->where('guard_name', 'web')->orderBy('name')->paginate(15);

        return view('livewire.admin.permissions-page', [
            'rows' => $rows,
            'moduleSummary' => $this->moduleSummary,
            // The table stays grouped by module while paging through it.
            'groupedRows' => $rows->getCollection()
                ->groupBy(fn (Permission $permission) => $this->moduleKey((string) $permission->name))
                ->map(fn (Collection $items, string $key) => [
                    'key' => $key,
                    'label' => $this->moduleLabel($key),
                    'rows' => $items->values(),
                ])
                ->values(),
            'canManage' => $this->canPermission('admin.permissions.manage'),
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
