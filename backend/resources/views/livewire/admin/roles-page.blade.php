<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Access control"
        title="Roles"
        description="Bundle permissions into reusable access roles. Roles are created for both the web and API guards."
    >
        <x-slot:actions>
            @if ($canManage)
                <x-ui.button icon="plus" wire:click="openCreateDrawer">New role</x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    <div class="ui-kpi-grid">
        <x-ui.stat-card
            label="Roles"
            :value="number_format($rows->total())"
            icon="shield"
            accent="brand"
            meta="Web guard"
        />
        <x-ui.stat-card
            label="Permissions"
            :value="number_format($this->permissions->count())"
            icon="key"
            accent="violet"
            meta="Assignable keys"
        />
        <x-ui.stat-card
            label="Modules"
            :value="count($this->permissionGroups)"
            icon="layers"
            accent="cyan"
            meta="Grouped by prefix"
        />
        <x-ui.stat-card
            label="Guards"
            value="web + api"
            icon="lock"
            accent="emerald"
            meta="Mirrored on save"
        />
    </div>

    <x-ui.data-table
        :columns="$canManage ? 4 : 3"
        :isEmpty="$rows->isEmpty()"
        :loading="true"
        empty-title="No roles yet"
        empty-description="Create a role to bundle permissions for your team."
        empty-icon="shield"
    >
        <x-slot:head>
            <tr>
                <th scope="col">Role</th>
                <th scope="col">Permissions</th>
                <th scope="col">Created</th>
                @if ($canManage)
                    <th scope="col" class="text-right">Actions</th>
                @endif
            </tr>
        </x-slot:head>

        @foreach ($rows as $row)
            @php
                $permissionNames = $row->permissions->pluck('name')->sort()->values();
            @endphp

            <tr wire:key="role-row-{{ $row->id }}">
                <td>
                    <div class="flex items-center gap-2.5">
                        <span class="ui-stat-icon ui-accent-brand h-8 w-8 rounded-lg">
                            <x-ui.icon name="shield" class="h-4 w-4" />
                        </span>
                        <div class="min-w-0">
                            <p class="font-semibold text-[color:var(--ink)]">{{ $row->name }}</p>
                            <p class="text-[11px] text-[color:var(--ink-3)]">#{{ $row->id }} · {{ $row->guard_name }} guard</p>
                        </div>
                    </div>
                </td>

                <td x-data="{ open: false }">
                    @if ($permissionNames->isEmpty())
                        <span class="ui-muted text-xs">No permissions — no access</span>
                    @else
                        <div class="flex flex-wrap items-center gap-1">
                            <span class="ui-badge ui-badge-neutral">{{ $permissionNames->count() }}</span>
                            @foreach ($permissionNames->take(3) as $permissionName)
                                <span class="ui-code">{{ $permissionName }}</span>
                            @endforeach

                            @if ($permissionNames->count() > 3)
                                <button type="button" class="ui-badge ui-badge-brand" @click="open = !open" x-show="!open">
                                    +{{ $permissionNames->count() - 3 }} more
                                </button>
                                <span x-show="open" x-cloak class="flex flex-wrap gap-1">
                                    @foreach ($permissionNames->slice(3) as $permissionName)
                                        <span class="ui-code">{{ $permissionName }}</span>
                                    @endforeach
                                </span>
                            @endif
                        </div>
                    @endif
                </td>

                <td>
                    <p class="text-xs font-medium text-[color:var(--ink-2)]">{{ $row->created_at?->format('d M Y') ?? '—' }}</p>
                    <p class="text-[11px] text-[color:var(--ink-3)]">{{ $row->created_at?->diffForHumans() ?? '' }}</p>
                </td>

                @if ($canManage)
                    <td class="text-right">
                        <x-ui.action-menu>
                            <x-ui.action-menu-item icon="trash" danger wire-click="confirmRemove({{ $row->id }})">
                                Delete role
                            </x-ui.action-menu-item>
                        </x-ui.action-menu>
                    </td>
                @endif
            </tr>
        @endforeach

        <x-slot:emptyAction>
            @if ($canManage)
                <x-ui.button size="sm" icon="plus" wire:click="openCreateDrawer">New role</x-ui.button>
            @endif
        </x-slot:emptyAction>

        <x-slot:footer>
            <x-zkteco.pager :paginator="$rows" />
        </x-slot:footer>
    </x-ui.data-table>

    {{-- Create ------------------------------------------------------------ --}}
    @if ($showFormDrawer)
        @php
            $groups = $this->permissionGroups;
            $selectedIds = array_map('intval', $permissionIds);
        @endphp

        <x-ui.drawer
            title="New role"
            subtitle="Pick a name, then choose the permissions this role grants."
            close="closeCreateDrawer"
            wide
        >
            <div class="space-y-4">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
                    <x-ui.field
                        label="Role name"
                        for="role-name"
                        hint="Must be unique. The role is created for both guards."
                        :error="$errors->first('name')"
                    >
                        <x-ui.input id="role-name" type="text" wire:model.defer="name" placeholder="e.g. Attendance Supervisor" autocomplete="off" />
                    </x-ui.field>

                    <div class="pb-1">
                        <x-ui.badge variant="brand">{{ count($selectedIds) }} selected</x-ui.badge>
                    </div>
                </div>

                <div class="ui-divider"></div>

                <div class="flex items-center justify-between gap-2">
                    <p class="ui-section-title">Permission matrix</p>
                    <span class="text-[11px] text-[color:var(--ink-3)]">Grouped by module prefix</span>
                </div>

                @forelse ($groups as $group)
                    @php
                        $groupJson = '['.implode(',', $group['ids']).']';
                        $allSelected = count($group['ids']) > 0 && array_diff($group['ids'], $selectedIds) === [];
                    @endphp

                    <section class="rounded-xl border border-[color:var(--border)]" wire:key="permission-group-{{ $group['key'] }}">
                        <header class="flex flex-wrap items-center justify-between gap-2 border-b border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2">
                            <div class="flex items-center gap-2">
                                <span class="ui-section-title">{{ $group['label'] }}</span>
                                <x-ui.badge variant="neutral">{{ count($group['ids']) }}</x-ui.badge>
                            </div>
                            <x-ui.button
                                variant="ghost"
                                size="xs"
                                icon="{{ $allSelected ? 'x' : 'check' }}"
                                wire:click="toggleGroup({{ $groupJson }})"
                            >
                                {{ $allSelected ? 'Clear all' : 'Select all' }}
                            </x-ui.button>
                        </header>

                        <div class="grid grid-cols-1 gap-1 p-3 sm:grid-cols-2">
                            @foreach ($group['items'] as $item)
                                <div wire:key="permission-{{ $item['id'] }}">
                                    <x-ui.checkbox
                                        wire:model.defer="permissionIds"
                                        value="{{ $item['id'] }}"
                                        :label="$item['name']"
                                    />
                                </div>
                            @endforeach
                        </div>
                    </section>
                @empty
                    <x-ui.empty-state
                        icon="key"
                        title="No permissions defined"
                        description="Add permission keys on the Permissions page first."
                    />
                @endforelse
            </div>

            <x-slot:footer>
                <div class="flex flex-wrap justify-end gap-2">
                    <x-ui.button variant="secondary" wire:click="closeCreateDrawer">Cancel</x-ui.button>
                    <x-ui.button icon="check" wire:click="save" wire:loading.attr="disabled">Create role</x-ui.button>
                </div>
            </x-slot:footer>
        </x-ui.drawer>
    @endif

    {{-- Delete confirmation ----------------------------------------------- --}}
    @if ($deletingId)
        <x-ui.modal
            title="Delete role?"
            subtitle="The role is removed from both the web and API guards."
            max-width="max-w-md"
            close="cancelRemove"
        >
            <p class="text-sm text-[color:var(--ink-2)]">
                You are about to delete
                <strong class="text-[color:var(--ink)]">{{ $this->deletingRole?->name ?? 'this role' }}</strong>.
                Users holding it will lose the permissions it grants.
            </p>

            <x-slot:footer>
                <x-ui.button variant="secondary" wire:click="cancelRemove">Cancel</x-ui.button>
                <x-ui.button variant="danger" icon="trash" wire:click="removeConfirmed">Delete role</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
