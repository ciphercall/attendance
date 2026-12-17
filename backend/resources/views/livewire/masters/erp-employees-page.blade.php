<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Master Data"
        title="ERP Employees"
        description="The employee directory the mobile app resolves against. An employee missing here cannot be matched to a sector, department or device PIN."
    >
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-2">
                @canPermission('masters.sync')
                    <x-ui.button
                        variant="secondary"
                        size="sm"
                        icon="refresh"
                        x-data
                        x-on:click="$dispatch('master-sync-request'); document.getElementById('master-sync-panel')?.scrollIntoView({ behavior: 'smooth', block: 'center' })"
                    >Sync now</x-ui.button>
                @endcanPermission
                <x-zkteco.master-nav />
            </div>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="ui-kpi-grid">
        <x-ui.stat-card
            label="Employees"
            :value="number_format($total)"
            meta="Mirrored from the ERP directory"
            accent="brand"
            icon="users"
        />
        <x-ui.stat-card
            label="With a device PIN"
            :value="number_format(max($total - $withoutPin, 0))"
            meta="Matchable to a ZKTeco device user"
            accent="emerald"
            icon="fingerprint"
        />
        <x-ui.stat-card
            label="Without a device PIN"
            :value="number_format($withoutPin)"
            :meta="$withoutPin > 0 ? 'These cannot be matched to a ZKTeco device user.' : 'Every employee has a device PIN.'"
            :accent="$withoutPin > 0 ? 'amber' : 'emerald'"
            icon="alert-triangle"
        />
        <x-ui.stat-card
            label="Without a sector"
            :value="number_format($withoutSector)"
            :meta="$withoutSector > 0 ? 'Their reports fall outside every sector scope.' : 'Every employee is assigned to a sector.'"
            :accent="$withoutSector > 0 ? 'amber' : 'emerald'"
            icon="layers"
        />
    </div>

    <x-ui.card class="overflow-hidden" body-class="p-0">
        <livewire:masters.master-sync-panel />
    </x-ui.card>

    <x-ui.card class="overflow-hidden" body-class="p-0">
        <x-slot:header>
            <div class="flex w-full flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h3 class="ui-card-title">
                        <x-ui.icon name="users" class="h-4 w-4 text-[color:var(--brand)]" />
                        All employees
                    </h3>
                    <p class="ui-card-subtitle">
                        @if ($rows->total() > 0)
                            Showing {{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ number_format($rows->total()) }}
                        @else
                            Nothing to list yet
                        @endif
                    </p>
                </div>

                <div class="flex flex-1 flex-wrap items-center justify-end gap-2">
                    <label for="employee-search" class="sr-only">Search employees</label>
                    <div class="relative w-full sm:w-96">
                        <x-ui.icon name="search" class="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-[color:var(--ink-3)]" />
                        <input
                            id="employee-search"
                            type="search"
                            placeholder="Search by name, employee ID, sector, department or designation…"
                            class="ui-input pl-8"
                            wire:model.live.debounce.300ms="search"
                        />
                    </div>
                    <span wire:loading class="inline-flex items-center gap-1.5 text-xs text-[color:var(--ink-3)]">
                        <x-ui.icon name="refresh" class="h-3.5 w-3.5 animate-spin" />
                        Loading…
                    </span>
                </div>
            </div>
        </x-slot:header>

        <x-ui.data-table
            class="rounded-none border-0 shadow-none"
            :columns="9"
            :is-empty="$rows->isEmpty()"
            :loading="true"
            empty-title="No employees yet"
            empty-description="Run the ERP sync above to pull the employee directory from the ERP."
            empty-icon="users"
        >
            <x-slot:head>
                <tr>
                    <x-zkteco.sortable-th column="name" label="Employee" />
                    <x-zkteco.sortable-th column="emp_id" label="Emp ID" />
                    <th scope="col">PIN</th>
                    <x-zkteco.sortable-th column="erp_sectors.name" label="Sector" />
                    <th scope="col">Department</th>
                    <th scope="col">Designation</th>
                    <th scope="col">Devices</th>
                    <x-zkteco.sortable-th column="synced_at" label="Last synced" />
                    <th scope="col" class="text-right">Actions</th>
                </tr>
            </x-slot:head>

            @foreach ($rows as $row)
                <tr wire:key="employee-{{ $row->erp_employee_id }}" x-data="{ detail: false }">
                    <td>
                        <div class="flex items-center gap-2">
                            <x-ui.avatar :name="$row->name" size="sm" />
                            <div class="min-w-0">
                                <p class="truncate font-semibold text-[color:var(--ink)]">{{ $row->name }}</p>
                                <p class="text-[11px] text-[color:var(--ink-3)]">ERP employee #{{ $row->erp_employee_id }}</p>
                            </div>
                        </div>
                    </td>

                    <td class="font-mono text-xs text-[color:var(--ink-2)]">{{ $row->emp_id ?: '—' }}</td>

                    <td>
                        @if ($row->pin)
                            <span class="ui-code">{{ $row->pin }}</span>
                        @else
                            <x-zkteco.status-chip variant="warning">None</x-zkteco.status-chip>
                        @endif
                    </td>

                    <td>
                        @if ($row->sector)
                            <div class="min-w-0">
                                <p class="text-[color:var(--ink-2)]">{{ $row->sector->name }}</p>
                                @if ($row->sector->sector_code !== null)
                                    <p class="font-mono text-[11px] text-[color:var(--ink-3)]">Code {{ $row->sector->sector_code }}</p>
                                @endif
                            </div>
                        @else
                            <x-zkteco.status-chip variant="warning">None</x-zkteco.status-chip>
                        @endif
                    </td>

                    <td class="text-[color:var(--ink-2)]">{{ $row->department?->name ?: ($row->department_name ?: '—') }}</td>

                    <td class="text-[color:var(--ink-2)]">{{ $row->designation?->name ?: ($row->designation_name ?: '—') }}</td>

                    @php($sync = $deviceSync[(int) $row->erp_employee_id] ?? null)
                    <td class="whitespace-nowrap text-xs">
                        @if ($sync === null || $sync['devices'] === 0)
                            <span class="text-[color:var(--ink-3)]">—</span>
                        @elseif ($sync['failed'] > 0)
                            <x-zkteco.status-chip variant="danger">{{ $sync['synced'] }}/{{ $sync['devices'] }} · {{ $sync['failed'] }} failed</x-zkteco.status-chip>
                        @elseif ($sync['synced'] > 0)
                            <x-zkteco.status-chip variant="success">{{ $sync['synced'] }}/{{ $sync['devices'] }} synced</x-zkteco.status-chip>
                        @else
                            <x-zkteco.status-chip variant="warning">{{ $sync['devices'] }} queued</x-zkteco.status-chip>
                        @endif
                    </td>

                    <td class="whitespace-nowrap text-xs text-[color:var(--ink-3)]">
                        {{ $row->synced_at?->format('Y-m-d H:i') ?? '—' }}
                    </td>

                    <td class="text-right">
                        <div class="flex justify-end">
                            <x-ui.action-menu label="Employee actions">
                                <x-ui.action-menu-item icon="eye" x-on:click="detail = true">View details</x-ui.action-menu-item>
                                <x-ui.action-menu-item :href="route('machines.device-user-sync', ['employee' => $row->erp_employee_id])" icon="users">Manage device sync</x-ui.action-menu-item>
                            </x-ui.action-menu>
                        </div>

                        {{-- Read-only detail drawer: every field the row holds,
                             rendered with the row, so opening it costs no request. --}}
                        <div
                            x-show="detail"
                            x-cloak
                            x-transition.opacity.duration.150ms
                            class="ui-drawer-overlay"
                            x-on:click.self="detail = false"
                            x-on:keydown.escape.window="detail = false"
                        >
                            <div class="ui-drawer" role="dialog" aria-modal="true" aria-label="ERP employee details">
                                <div class="ui-drawer-header">
                                    <div class="flex min-w-0 items-center gap-3">
                                        <x-ui.avatar :name="$row->name" size="lg" />
                                        <div class="min-w-0">
                                            <p class="ui-section-title">ERP employee</p>
                                            <h2 class="mt-1 truncate text-base font-semibold text-[color:var(--ink)]">{{ $row->name }}</h2>
                                            <p class="mt-0.5 text-xs text-[color:var(--ink-3)]">
                                                The directory row the mobile app resolves against.
                                            </p>
                                        </div>
                                    </div>
                                    <button type="button" class="ui-icon-btn" x-on:click="detail = false" aria-label="Close panel">
                                        <x-ui.icon name="x" class="h-4 w-4" />
                                    </button>
                                </div>

                                <div class="ui-drawer-body space-y-4">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($row->pin)
                                            <x-ui.badge variant="success" dot>Device PIN {{ $row->pin }}</x-ui.badge>
                                        @else
                                            <x-ui.badge variant="warning" dot>No device PIN</x-ui.badge>
                                        @endif

                                        @if ($row->sector)
                                            <x-ui.badge variant="brand" dot>{{ $row->sector->name }}</x-ui.badge>
                                        @else
                                            <x-ui.badge variant="warning" dot>No sector</x-ui.badge>
                                        @endif

                                        @if ($row->department)
                                            <x-ui.badge variant="neutral">{{ $row->department->name }}</x-ui.badge>
                                        @elseif ($row->department_name)
                                            <x-ui.badge variant="neutral">{{ $row->department_name }}</x-ui.badge>
                                        @else
                                            <x-ui.badge variant="warning">No department</x-ui.badge>
                                        @endif
                                    </div>

                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <x-ui.field label="Employee name">
                                            <p class="text-sm text-[color:var(--ink)]">{{ $row->name }}</p>
                                        </x-ui.field>

                                        <x-ui.field label="Employee ID" hint="The id the ERP payroll carries.">
                                            @if ($row->emp_id)
                                                <div class="flex items-center gap-1">
                                                    <span class="ui-code">{{ $row->emp_id }}</span>
                                                    <x-ui.copy-button :value="$row->emp_id" label="Copy employee id" />
                                                </div>
                                            @else
                                                <p class="text-sm text-[color:var(--ink-3)]">Not set upstream</p>
                                            @endif
                                        </x-ui.field>

                                        <x-ui.field label="Device PIN" hint="What the ZKTeco device matches a punch against.">
                                            @if ($row->pin)
                                                <div class="flex items-center gap-1">
                                                    <span class="ui-code">{{ $row->pin }}</span>
                                                    <x-ui.copy-button :value="$row->pin" label="Copy device PIN" />
                                                </div>
                                            @else
                                                <p class="text-sm text-[color:var(--ink-3)]">No PIN — cannot be matched to a device user</p>
                                            @endif
                                        </x-ui.field>

                                        <x-ui.field label="ERP employee id" hint="Internal to this application — it is the directory key.">
                                            <div class="flex items-center gap-1">
                                                <span class="ui-code">{{ $row->erp_employee_id }}</span>
                                                <x-ui.copy-button :value="$row->erp_employee_id" label="Copy ERP employee id" />
                                            </div>
                                        </x-ui.field>

                                        <x-ui.field label="Sector">
                                            @if ($row->sector)
                                                <div class="flex flex-wrap items-center gap-1">
                                                    <span class="text-sm text-[color:var(--ink)]">{{ $row->sector->name }}</span>
                                                    @if ($row->sector->sector_code !== null)
                                                        <span class="ui-code">{{ $row->sector->sector_code }}</span>
                                                        <x-ui.copy-button :value="$row->sector->sector_code" label="Copy sector code" />
                                                    @endif
                                                </div>
                                            @else
                                                <p class="text-sm text-[color:var(--ink-3)]">No sector — reports fall outside every sector scope</p>
                                            @endif
                                        </x-ui.field>

                                        <x-ui.field label="Sector id">
                                            @if ($row->sector_id)
                                                <div class="flex items-center gap-1">
                                                    <span class="ui-code">{{ $row->sector_id }}</span>
                                                    <x-ui.copy-button :value="$row->sector_id" label="Copy sector id" />
                                                </div>
                                            @else
                                                <p class="text-sm text-[color:var(--ink-3)]">Not assigned</p>
                                            @endif
                                        </x-ui.field>

                                        <x-ui.field label="Department">
                                            <p class="text-sm text-[color:var(--ink)]">{{ $row->department?->name ?? '—' }}</p>
                                        </x-ui.field>

                                        <x-ui.field label="Designation">
                                            <p class="text-sm text-[color:var(--ink)]">{{ $row->designation?->name ?? '—' }}</p>
                                        </x-ui.field>

                                        <x-ui.field label="Department as recorded in the ERP">
                                            <p class="text-sm text-[color:var(--ink)]">{{ $row->department_name ?: '—' }}</p>
                                        </x-ui.field>

                                        <x-ui.field label="Designation as recorded in the ERP">
                                            <p class="text-sm text-[color:var(--ink)]">{{ $row->designation_name ?: '—' }}</p>
                                        </x-ui.field>
                                    </div>

                                    <div>
                                        <p class="ui-section-title">Sync</p>
                                        <div class="mt-2 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2">
                                            <span class="text-xs text-[color:var(--ink-2)]">Last synced from the ERP</span>
                                            <span class="text-xs font-semibold tabular-nums text-[color:var(--ink)]">
                                                {{ $row->synced_at?->format('Y-m-d H:i:s') ?? 'Never synced' }}
                                            </span>
                                        </div>
                                    </div>
                                </div>

                                <div class="ui-drawer-footer flex flex-wrap items-center justify-end gap-2">
                                    <x-ui.button variant="secondary" size="sm" x-on:click="detail = false">Close</x-ui.button>
                                </div>
                            </div>
                        </div>
                    </td>
                </tr>
            @endforeach

            <x-slot:footer>
                <x-zkteco.pager :paginator="$rows" />
            </x-slot:footer>
        </x-ui.data-table>
    </x-ui.card>
</div>
