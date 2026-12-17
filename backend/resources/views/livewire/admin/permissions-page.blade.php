<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Access control"
        title="Permissions"
        description="Canonical permission keys used by the web and API guards. Grouped by module prefix."
    >
        <x-slot:actions>
            @if ($canManage)
                <x-ui.button icon="plus" wire:click="openCreateModal">Add permission</x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    <div class="ui-kpi-grid">
        <x-ui.stat-card
            label="Permission keys"
            :value="number_format($rows->total())"
            icon="key"
            accent="brand"
            meta="Web guard"
        />
        <x-ui.stat-card
            label="Modules"
            :value="count($moduleSummary)"
            icon="layers"
            accent="cyan"
            meta="First key segment"
        />
        <x-ui.stat-card
            label="Guards"
            value="web + api"
            icon="shield"
            accent="violet"
            meta="Mirrored on save"
        />
    </div>

    @if (count($moduleSummary))
        <x-ui.card title="Modules" icon="layers" subtitle="Every key a role can be granted, counted by module.">
            <div class="flex flex-wrap gap-2">
                @foreach ($moduleSummary as $module)
                    <span class="ui-chip">
                        {{ $module['label'] }}
                        <span class="ui-badge ui-badge-brand">{{ $module['total'] }}</span>
                    </span>
                @endforeach
            </div>
        </x-ui.card>
    @endif

    <x-ui.data-table
        :columns="$canManage ? 3 : 2"
        :isEmpty="$rows->isEmpty()"
        :loading="true"
        empty-title="No permissions yet"
        empty-description="Add the first permission key to start building roles."
        empty-icon="key"
    >
        <x-slot:head>
            <tr>
                <th scope="col">Module</th>
                <th scope="col">Permission key</th>
                @if ($canManage)
                    <th scope="col" class="text-right">Actions</th>
                @endif
            </tr>
        </x-slot:head>

        @foreach ($groupedRows as $group)
            <tr class="ui-surface-2" wire:key="permission-group-row-{{ $group['key'] }}">
                <td colspan="{{ $canManage ? 3 : 2 }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="ui-section-title">{{ $group['label'] }}</span>
                        <x-ui.badge variant="neutral">{{ $group['rows']->count() }} on this page</x-ui.badge>
                    </div>
                </td>
            </tr>

            @foreach ($group['rows'] as $row)
                <tr wire:key="permission-row-{{ $row->id }}">
                    <td>
                        <span class="ui-muted text-xs">{{ $group['label'] }}</span>
                    </td>
                    <td>
                        <span class="ui-code">{{ $row->name }}</span>
                    </td>
                    @if ($canManage)
                        <td class="text-right">
                            <x-ui.action-menu>
                                <x-ui.action-menu-item icon="trash" danger wire-click="confirmDelete({{ $row->id }})">
                                    Delete permission
                                </x-ui.action-menu-item>
                            </x-ui.action-menu>
                        </td>
                    @endif
                </tr>
            @endforeach
        @endforeach

        <x-slot:emptyAction>
            @if ($canManage)
                <x-ui.button size="sm" icon="plus" wire:click="openCreateModal">Add permission</x-ui.button>
            @endif
        </x-slot:emptyAction>

        <x-slot:footer>
            <x-zkteco.pager :paginator="$rows" />
        </x-slot:footer>
    </x-ui.data-table>

    {{-- Add --------------------------------------------------------------- --}}
    @if ($showCreateModal)
        <x-ui.modal
            title="Add permission"
            subtitle="The key is created for both the web and API guards."
            max-width="max-w-lg"
            close="closeCreateModal"
        >
            <x-ui.field
                label="Permission key"
                for="permission-name"
                hint="Use dotted keys, e.g. reports.hub.view — the first segment becomes the module."
                :error="$errors->first('name')"
            >
                <x-ui.input
                    id="permission-name"
                    type="text"
                    wire:model.defer="name"
                    placeholder="module.resource.action"
                    class="font-mono"
                    autocomplete="off"
                />
            </x-ui.field>

            <x-slot:footer>
                <x-ui.button variant="secondary" wire:click="closeCreateModal">Cancel</x-ui.button>
                <x-ui.button icon="check" wire:click="save" wire:loading.attr="disabled">Add permission</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif

    {{-- Delete confirmation ----------------------------------------------- --}}
    @if ($deletingId)
        <x-ui.modal
            title="Delete permission?"
            subtitle="Every guard copy of the key is removed."
            max-width="max-w-md"
            close="cancelDelete"
        >
            <p class="text-sm text-[color:var(--ink-2)]">
                You are about to delete
                <span class="ui-code">{{ $this->deletingPermission?->name ?? 'this permission' }}</span>.
                Roles that rely on it will lose that access.
            </p>

            <x-slot:footer>
                <x-ui.button variant="secondary" wire:click="cancelDelete">Cancel</x-ui.button>
                <x-ui.button variant="danger" icon="trash" wire:click="deleteConfirmed">Delete permission</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
