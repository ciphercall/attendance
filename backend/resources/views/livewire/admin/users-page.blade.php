<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Administration"
        title="Users"
        description="Manage application users, access roles, managed sectors, and credentials."
    >
        <x-slot:actions>
            @if ($canManage)
                <x-ui.button icon="user-plus" wire:click="openCreateModal">Add user</x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    <div class="ui-kpi-grid">
        <x-ui.stat-card
            label="Total users"
            :value="number_format($stats['total'])"
            icon="users"
            accent="brand"
            meta="Directory size"
        />
        <x-ui.stat-card
            label="Admins"
            :value="number_format($stats['admins'])"
            icon="shield"
            accent="violet"
            meta="Full access flag"
        />
        <x-ui.stat-card
            label="Super admins"
            :value="number_format($stats['super_admins'])"
            icon="badge-check"
            accent="amber"
            meta="Protected accounts"
        />
        <x-ui.stat-card
            label="No sector assigned"
            :value="number_format($stats['unassigned_sectors'])"
            icon="layers"
            accent="rose"
            meta="No managed sector"
        />
    </div>

    <x-ui.card title="Search users" icon="filter" subtitle="Filter by name or email address.">
        <div class="grid grid-cols-1 items-end gap-3 md:grid-cols-[minmax(0,1fr)_auto]">
            <x-ui.field label="Search" for="user-search" hint="Results update as you type.">
                <div class="relative">
                    <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-[color:var(--ink-3)]">
                        <x-ui.icon name="search" class="h-4 w-4" />
                    </span>
                    <x-ui.input
                        id="user-search"
                        type="search"
                        wire:model.live.debounce.300ms="search"
                        placeholder="Search by name or email…"
                        class="pl-9"
                        autocomplete="off"
                    />
                </div>
            </x-ui.field>

            <div class="flex flex-wrap items-center gap-2 pb-0.5">
                <x-ui.badge variant="neutral">{{ number_format($rows->total()) }} matching</x-ui.badge>
                <x-ui.button variant="secondary" size="sm" icon="rotate-ccw" wire:click="$set('search', '')">
                    Reset
                </x-ui.button>
                <span wire:loading class="ui-badge ui-badge-info">Loading…</span>
            </div>
        </div>
    </x-ui.card>

    <x-ui.data-table
        :columns="$canManage ? 6 : 5"
        :isEmpty="$rows->isEmpty()"
        :loading="true"
        empty-title="No users found"
        empty-description="Adjust the search, or add the first account."
        empty-icon="users"
    >
        <x-slot:head>
            <tr>
                <th scope="col">User</th>
                <th scope="col">Roles</th>
                <th scope="col">Sectors</th>
                <th scope="col">Status</th>
                <th scope="col">Created</th>
                @if ($canManage)
                    <th scope="col" class="text-right">Actions</th>
                @endif
            </tr>
        </x-slot:head>

        @foreach ($rows as $row)
            @php
                $roleNames = $row->roles->pluck('name');
                // `sector_code` may be absent on databases that have not run the
                // latest migration, so labels resolve through the null-safe map.
                $rowSectors = $row->managedSectors
                    ->map(fn ($managed) => $sectorNames[$managed->sector_id] ?? null)
                    ->filter()
                    ->values();
            @endphp

            <tr wire:key="user-row-{{ $row->id }}">
                <td>
                    <div class="flex items-center gap-2.5">
                        <x-ui.avatar :name="$row->name" />
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="font-semibold text-[color:var(--ink)]">{{ $row->name }}</span>
                                @if ($row->is_super_admin)
                                    <x-ui.badge variant="warning">Super admin</x-ui.badge>
                                @elseif ($row->is_admin)
                                    <x-ui.badge variant="info">Admin</x-ui.badge>
                                @endif
                            </div>
                            <p class="truncate text-xs text-[color:var(--ink-3)]">{{ $row->email }}</p>
                        </div>
                    </div>
                </td>

                <td>
                    <div class="flex flex-wrap gap-1">
                        @forelse ($roleNames->take(2) as $roleName)
                            <x-ui.badge variant="brand">{{ $roleName }}</x-ui.badge>
                        @empty
                            <span class="ui-muted text-xs">—</span>
                        @endforelse
                        @if ($roleNames->count() > 2)
                            <x-ui.badge variant="neutral">+{{ $roleNames->count() - 2 }}</x-ui.badge>
                        @endif
                    </div>
                </td>

                <td>
                    <div class="flex flex-wrap gap-1">
                        @forelse ($rowSectors->take(2) as $sectorLabel)
                            <x-ui.badge variant="neutral">{{ $sectorLabel }}</x-ui.badge>
                        @empty
                            <span class="ui-muted text-xs">—</span>
                        @endforelse
                        @if ($rowSectors->count() > 2)
                            <x-ui.badge variant="neutral">+{{ $rowSectors->count() - 2 }}</x-ui.badge>
                        @endif
                    </div>
                </td>

                <td>
                    <x-ui.badge :variant="$row->status ? 'success' : 'danger'" dot>
                        {{ $row->status ? 'Active' : 'Inactive' }}
                    </x-ui.badge>
                </td>

                <td>
                    <p class="text-xs font-medium text-[color:var(--ink-2)]">{{ $row->created_at?->format('d M Y') ?? '—' }}</p>
                    <p class="text-[11px] text-[color:var(--ink-3)]">{{ $row->created_at?->format('H:i') ?? '' }}</p>
                </td>

                @if ($canManage)
                    <td class="text-right">
                        <x-ui.action-menu>
                            <x-ui.action-menu-item icon="eye" wire-click="openDetail({{ $row->id }})">
                                View details
                            </x-ui.action-menu-item>
                            <x-ui.action-menu-item icon="edit" wire-click="edit({{ $row->id }})">
                                Edit user
                            </x-ui.action-menu-item>
                            @unless ($row->is_super_admin)
                                <x-ui.action-menu-item icon="refresh" wire-click="toggleStatus({{ $row->id }})">
                                    {{ $row->status ? 'Deactivate' : 'Activate' }}
                                </x-ui.action-menu-item>
                                <div class="ui-dropdown-divider"></div>
                                <x-ui.action-menu-item icon="trash" danger wire-click="confirmDelete({{ $row->id }})">
                                    Delete user
                                </x-ui.action-menu-item>
                            @endunless
                        </x-ui.action-menu>
                    </td>
                @endif
            </tr>
        @endforeach

        <x-slot:emptyAction>
            @if ($canManage)
                <x-ui.button size="sm" icon="user-plus" wire:click="openCreateModal">Add user</x-ui.button>
            @endif
        </x-slot:emptyAction>

        <x-slot:footer>
            <x-zkteco.pager :paginator="$rows" />
        </x-slot:footer>
    </x-ui.data-table>

    {{-- Create ------------------------------------------------------------ --}}
    @if ($showCreateModal)
        <x-ui.modal
            title="Add user"
            subtitle="Create an account, then assign roles and managed sectors."
            max-width="max-w-3xl"
            close="closeCreateModal"
        >
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <x-ui.field label="Full name" for="create-name" :error="$errors->first('name')">
                    <x-ui.input id="create-name" type="text" wire:model.defer="name" placeholder="Jane Dela Cruz" autocomplete="off" />
                </x-ui.field>

                <x-ui.field label="Email address" for="create-email" :error="$errors->first('email')">
                    <x-ui.input id="create-email" type="email" wire:model.defer="email" placeholder="jane@company.com" autocomplete="off" />
                </x-ui.field>

                <x-ui.field label="Password" for="create-password" hint="Minimum 6 characters." :error="$errors->first('password')">
                    <x-ui.input id="create-password" type="password" wire:model.defer="password" placeholder="••••••••" autocomplete="new-password" />
                </x-ui.field>

                <x-ui.field label="Roles" hint="Roles are mirrored to the API guard.">
                    <div class="max-h-40 space-y-1 overflow-y-auto rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] p-2">
                        @forelse ($this->roles as $role)
                            <div wire:key="create-role-{{ $role->id }}">
                                <x-ui.checkbox wire:model.defer="roleIds" value="{{ $role->id }}" :label="$role->name" />
                            </div>
                        @empty
                            <p class="text-xs text-[color:var(--ink-3)]">No roles defined yet.</p>
                        @endforelse
                    </div>
                </x-ui.field>

                <x-ui.field label="Managed sectors" hint="Optional. Users without a sector are flagged in the KPI strip.">
                    <div class="max-h-40 space-y-1 overflow-y-auto rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] p-2">
                        @forelse ($this->sectors as $sector)
                            <div wire:key="create-sector-{{ $sector->id }}">
                                <x-ui.checkbox wire:model.defer="sectorIds" value="{{ $sector->id }}">
                                    {{ $sector->name }}@if (($sector->sector_code ?? null) !== null) ({{ $sector->sector_code }})@endif
                                </x-ui.checkbox>
                            </div>
                        @empty
                            <p class="text-xs text-[color:var(--ink-3)]">No sectors synced yet.</p>
                        @endforelse
                    </div>
                </x-ui.field>

                <div class="space-y-2">
                    <p class="ui-label">Access flags</p>
                    <x-ui.checkbox wire:model.defer="is_admin" label="Admin (full access)" />
                    <x-ui.checkbox wire:model.defer="is_super_admin" label="Super Admin" />
                    @error('is_admin') <p class="ui-error">{{ $message }}</p> @enderror
                    @error('is_super_admin') <p class="ui-error">{{ $message }}</p> @enderror
                </div>
            </div>

            <x-slot:footer>
                <x-ui.button variant="secondary" wire:click="closeCreateModal">Cancel</x-ui.button>
                <x-ui.button icon="check" wire:click="save" wire:loading.attr="disabled">Create user</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif

    {{-- Edit -------------------------------------------------------------- --}}
    @if ($showEditModal)
        <x-ui.drawer
            title="Edit user"
            subtitle="Leave the password blank to keep the current one."
            close="cancel"
            wide
        >
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <x-ui.field label="Full name" for="edit-name" :error="$errors->first('edit_name')">
                    <x-ui.input id="edit-name" type="text" wire:model.defer="edit_name" autocomplete="off" />
                </x-ui.field>

                <x-ui.field label="Email address" for="edit-email" :error="$errors->first('edit_email')">
                    <x-ui.input id="edit-email" type="email" wire:model.defer="edit_email" autocomplete="off" />
                </x-ui.field>

                <x-ui.field label="New password" for="edit-password" hint="Leave blank to keep the current password." :error="$errors->first('edit_password')">
                    <x-ui.input id="edit-password" type="password" wire:model.defer="edit_password" autocomplete="new-password" />
                </x-ui.field>

                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="ERP user id" for="edit-erp-user-id" :error="$errors->first('edit_erp_user_id')">
                        <x-ui.input id="edit-erp-user-id" type="number" min="1" wire:model.defer="edit_erp_user_id" />
                    </x-ui.field>

                    <x-ui.field label="Employee id" for="edit-employee-id" :error="$errors->first('edit_employee_id')">
                        <x-ui.input id="edit-employee-id" type="number" min="1" wire:model.defer="edit_employee_id" />
                    </x-ui.field>
                </div>

                <x-ui.field label="Roles" hint="Saved to both the web and API guards.">
                    <div class="max-h-40 space-y-1 overflow-y-auto rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] p-2">
                        @forelse ($this->roles as $role)
                            <div wire:key="edit-role-{{ $role->id }}">
                                <x-ui.checkbox wire:model.defer="edit_roleIds" value="{{ $role->id }}" :label="$role->name" />
                            </div>
                        @empty
                            <p class="text-xs text-[color:var(--ink-3)]">No roles defined yet.</p>
                        @endforelse
                    </div>
                </x-ui.field>

                <x-ui.field label="Managed sectors">
                    <div class="max-h-40 space-y-1 overflow-y-auto rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] p-2">
                        @forelse ($this->sectors as $sector)
                            <div wire:key="edit-sector-{{ $sector->id }}">
                                <x-ui.checkbox wire:model.defer="edit_sectorIds" value="{{ $sector->id }}">
                                    {{ $sector->name }}@if (($sector->sector_code ?? null) !== null) ({{ $sector->sector_code }})@endif
                                </x-ui.checkbox>
                            </div>
                        @empty
                            <p class="text-xs text-[color:var(--ink-3)]">No sectors synced yet.</p>
                        @endforelse
                    </div>
                </x-ui.field>

                <div class="sm:col-span-2">
                    <x-ui.field label="Access flags" :error="$errors->first('edit_is_super_admin')">
                        <div class="flex flex-wrap items-center gap-5">
                            <x-ui.checkbox wire:model.defer="edit_is_admin" label="Admin (full access)" />
                            <x-ui.checkbox wire:model.defer="edit_is_super_admin" label="Super Admin" />
                        </div>
                    </x-ui.field>
                </div>
            </div>

            <x-slot:footer>
                <div class="flex flex-wrap justify-end gap-2">
                    <x-ui.button variant="secondary" wire:click="cancel">Cancel</x-ui.button>
                    <x-ui.button icon="check" wire:click="update" wire:loading.attr="disabled">Save changes</x-ui.button>
                </div>
            </x-slot:footer>
        </x-ui.drawer>
    @endif

    {{-- Detail ------------------------------------------------------------ --}}
    @if ($detailId)
        @php $detail = $this->detailUser; @endphp

        <x-ui.drawer title="User details" subtitle="Read-only summary of access and recent activity." close="closeDrawer" wide>
            @if ($detail)
                @php
                    $detailSectors = $detail->managedSectors
                        ->map(fn ($managed) => $sectorNames[$managed->sector_id] ?? null)
                        ->filter()
                        ->values();
                @endphp

                <div class="flex items-start gap-3">
                    <x-ui.avatar :name="$detail->name" size="lg" />
                    <div class="min-w-0">
                        <p class="text-base font-semibold text-[color:var(--ink)]">{{ $detail->name }}</p>
                        <p class="text-xs text-[color:var(--ink-3)]">{{ $detail->email }}</p>
                        <div class="mt-2 flex flex-wrap items-center gap-1.5">
                            <x-ui.badge :variant="$detail->status ? 'success' : 'danger'" dot>
                                {{ $detail->status ? 'Active' : 'Inactive' }}
                            </x-ui.badge>
                            @if ($detail->is_super_admin)
                                <x-ui.badge variant="warning">Super admin</x-ui.badge>
                            @elseif ($detail->is_admin)
                                <x-ui.badge variant="info">Admin</x-ui.badge>
                            @endif
                            <x-ui.badge variant="neutral">#{{ $detail->id }}</x-ui.badge>
                        </div>
                    </div>
                </div>

                <div class="ui-divider my-4"></div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <p class="ui-section-title">Roles</p>
                        <div class="mt-2 flex flex-wrap gap-1">
                            @forelse ($detail->roles as $role)
                                <x-ui.badge variant="brand">{{ $role->name }}</x-ui.badge>
                            @empty
                                <span class="ui-muted text-xs">No roles assigned</span>
                            @endforelse
                        </div>
                    </div>

                    <div>
                        <p class="ui-section-title">Managed sectors</p>
                        <div class="mt-2 flex flex-wrap gap-1">
                            @forelse ($detailSectors as $sectorLabel)
                                <x-ui.badge variant="neutral">{{ $sectorLabel }}</x-ui.badge>
                            @empty
                                <span class="ui-muted text-xs">No managed sector</span>
                            @endforelse
                        </div>
                    </div>
                </div>

                <div class="ui-divider my-4"></div>

                <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <dt class="ui-section-title">Created</dt>
                        <dd class="mt-1 text-sm text-[color:var(--ink-2)]">{{ $detail->created_at?->format('d M Y, H:i') ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="ui-section-title">Last updated</dt>
                        <dd class="mt-1 text-sm text-[color:var(--ink-2)]">{{ $detail->updated_at?->diffForHumans() ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="ui-section-title">ERP user id</dt>
                        <dd class="mt-1 text-sm text-[color:var(--ink-2)]">{{ $detail->erp_user_id ?: '—' }}</dd>
                    </div>
                    <div>
                        <dt class="ui-section-title">Employee id</dt>
                        <dd class="mt-1 text-sm text-[color:var(--ink-2)]">{{ $detail->employee_id ?: '—' }}</dd>
                    </div>
                </dl>

                <div class="ui-divider my-4"></div>

                <div class="flex items-center justify-between gap-2">
                    <p class="ui-section-title">Recent activity</p>
                    <span class="ui-badge ui-badge-neutral">{{ $this->detailActivity->count() }} entries</span>
                </div>

                <div class="mt-3">
                    @forelse ($this->detailActivity as $entry)
                        <div class="flex items-start gap-2 border-b border-[color:var(--border)] py-2 last:border-0" wire:key="detail-activity-{{ $entry->id }}">
                            <span class="ui-dot mt-1.5"></span>
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-[color:var(--ink-2)]">{{ $entry->action }}</p>
                                <p class="text-[11px] text-[color:var(--ink-3)]">
                                    @if ($entry->subject_type)
                                        {{ class_basename($entry->subject_type) }} #{{ $entry->subject_id }} ·
                                    @endif
                                    {{ $entry->created_at?->diffForHumans() ?? '—' }}
                                </p>
                            </div>
                        </div>
                    @empty
                        <x-ui.empty-state icon="activity" title="No recorded activity" description="Actions taken by this user will appear here." />
                    @endforelse
                </div>

            @else
                <x-ui.empty-state icon="user" title="User not found" description="The account may have been deleted." />
            @endif

            <x-slot:footer>
                <div class="flex flex-wrap justify-end gap-2">
                    <x-ui.button variant="secondary" wire:click="closeDrawer">Close</x-ui.button>
                    @if ($canManage && $detail)
                        <x-ui.button icon="edit" wire:click="edit({{ $detail->id }})">Edit user</x-ui.button>
                    @endif
                </div>
            </x-slot:footer>
        </x-ui.drawer>
    @endif

    {{-- Delete confirmation ----------------------------------------------- --}}
    @if ($deletingId)
        <x-ui.modal
            title="Delete user?"
            subtitle="This also removes the managed sector assignments."
            max-width="max-w-md"
            close="cancelDelete"
        >
            <p class="text-sm text-[color:var(--ink-2)]">
                You are about to delete
                <strong class="text-[color:var(--ink)]">{{ $this->deletingUser?->name ?? 'this user' }}</strong>.
                This action cannot be undone.
            </p>

            <x-slot:footer>
                <x-ui.button variant="secondary" wire:click="cancelDelete">Cancel</x-ui.button>
                <x-ui.button variant="danger" icon="trash" wire:click="deleteConfirmed">Delete user</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
