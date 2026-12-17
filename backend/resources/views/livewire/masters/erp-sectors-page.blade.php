<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Master Data"
        title="ERP Sectors"
        description="Approved sectors mirrored from the ERP. Employees are assigned to these — this is the sector an employee's profile resolves to, not a marketing sector."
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
            label="ERP sectors"
            :value="number_format($total)"
            meta="Mirrored from the approved ERP list"
            accent="brand"
            icon="layers"
        />
        <x-ui.stat-card
            label="Farm sectors"
            :value="number_format($farms)"
            meta="Flagged as a farm upstream"
            accent="emerald"
            icon="wheat"
        />
        <x-ui.stat-card
            label="Breeder sectors"
            :value="number_format(max($total - $farms, 0))"
            meta="Not flagged as a farm"
            accent="violet"
            icon="store"
        />
        <x-ui.stat-card
            label="No employees"
            :value="number_format($emptySectors)"
            :meta="$emptySectors > 0 ? 'Approved upstream but nobody is assigned.' : 'Every sector has at least one employee.'"
            :accent="$emptySectors > 0 ? 'amber' : 'emerald'"
            icon="users"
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
                        <x-ui.icon name="layers" class="h-4 w-4 text-[color:var(--brand)]" />
                        All ERP sectors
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
                    <label for="erp-sector-search" class="sr-only">Search ERP sectors</label>
                    <div class="relative w-full sm:w-72">
                        <x-ui.icon name="search" class="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-[color:var(--ink-3)]" />
                        <input
                            id="erp-sector-search"
                            type="search"
                            placeholder="Search ERP sectors by name or code…"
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
            :columns="7"
            :is-empty="$rows->isEmpty()"
            :loading="true"
            empty-title="No ERP sectors yet"
            empty-description="Run the ERP sync above, or wait for the scheduled run."
            empty-icon="layers"
        >
            <x-slot:head>
                <tr>
                    <x-zkteco.sortable-th column="name" label="Sector" />
                    <x-zkteco.sortable-th column="sector_code" label="Code" />
                    <th scope="col" title="Internal ERP row id — not the portable sector code.">ERP ID</th>
                    <th scope="col">Type</th>
                    <x-zkteco.sortable-th column="employees_count" label="Employees" />
                    <x-zkteco.sortable-th column="synced_at" label="Last synced" />
                    <th scope="col" class="text-right">Actions</th>
                </tr>
            </x-slot:head>

            @foreach ($rows as $row)
                <tr wire:key="erp-sector-{{ $row->id }}" x-data="{ detail: false }">
                    <td>
                        <div class="min-w-0">
                            <p class="truncate font-semibold text-[color:var(--ink)]">{{ $row->name }}</p>
                            <p class="text-[11px] text-[color:var(--ink-3)]">Employee sector</p>
                        </div>
                    </td>

                    <td>
                        @if ($row->sector_code !== null)
                            <span class="ui-code">{{ $row->sector_code }}</span>
                        @else
                            <span class="text-xs text-[color:var(--ink-3)]">—</span>
                        @endif
                    </td>

                    <td class="font-mono text-xs text-[color:var(--ink-3)]">{{ $row->id }}</td>

                    <td>
                        @if ($row->is_farm)
                            <x-zkteco.status-chip variant="success">Farm</x-zkteco.status-chip>
                        @else
                            <x-zkteco.status-chip variant="neutral">Breeder</x-zkteco.status-chip>
                        @endif
                    </td>

                    <td class="tabular-nums">
                        @if ($row->employees_count > 0)
                            <span class="font-semibold text-[color:var(--ink)]">{{ $row->employees_count }}</span>
                        @else
                            <x-zkteco.status-chip variant="warning">None</x-zkteco.status-chip>
                        @endif
                    </td>

                    <td class="whitespace-nowrap text-xs text-[color:var(--ink-3)]">
                        {{ $row->synced_at?->format('Y-m-d H:i') ?? '—' }}
                    </td>

                    <td class="text-right">
                        <div class="flex justify-end">
                            <x-ui.action-menu label="Sector actions">
                                <x-ui.action-menu-item icon="eye" x-on:click="detail = true">View details</x-ui.action-menu-item>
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
                            <div class="ui-drawer" role="dialog" aria-modal="true" aria-label="ERP sector details">
                                <div class="ui-drawer-header">
                                    <div class="min-w-0">
                                        <p class="ui-section-title">ERP sector</p>
                                        <h2 class="mt-1 text-base font-semibold text-[color:var(--ink)]">{{ $row->name }}</h2>
                                        <p class="mt-0.5 text-xs text-[color:var(--ink-3)]">
                                            Approved upstream and mirrored here — employees resolve their sector through this row.
                                        </p>
                                    </div>
                                    <button type="button" class="ui-icon-btn" x-on:click="detail = false" aria-label="Close panel">
                                        <x-ui.icon name="x" class="h-4 w-4" />
                                    </button>
                                </div>

                                <div class="ui-drawer-body space-y-4">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($row->is_farm)
                                            <x-ui.badge variant="success" dot>Farm sector</x-ui.badge>
                                        @else
                                            <x-ui.badge variant="neutral" dot>Breeder sector</x-ui.badge>
                                        @endif

                                        @if ($row->employees_count > 0)
                                            <x-ui.badge variant="brand">{{ $row->employees_count }} employees</x-ui.badge>
                                        @else
                                            <x-ui.badge variant="warning">No employees assigned</x-ui.badge>
                                        @endif
                                    </div>

                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <x-ui.field label="Sector code" hint="The portable code the ERP and the mobile app share.">
                                            @if ($row->sector_code !== null)
                                                <div class="flex items-center gap-1">
                                                    <span class="ui-code">{{ $row->sector_code }}</span>
                                                    <x-ui.copy-button :value="$row->sector_code" label="Copy sector code" />
                                                </div>
                                            @else
                                                <p class="text-sm text-[color:var(--ink-3)]">Not set upstream</p>
                                            @endif
                                        </x-ui.field>

                                        <x-ui.field label="ERP row id" hint="Internal to this application — never shown to the ERP.">
                                            <div class="flex items-center gap-1">
                                                <span class="ui-code">{{ $row->id }}</span>
                                                <x-ui.copy-button :value="$row->id" label="Copy ERP row id" />
                                            </div>
                                        </x-ui.field>

                                        <x-ui.field label="Sector type">
                                            <p class="text-sm text-[color:var(--ink)]">{{ $row->is_farm ? 'Farm' : 'Breeder' }}</p>
                                        </x-ui.field>

                                        <x-ui.field label="Employees assigned">
                                            <p class="text-sm tabular-nums text-[color:var(--ink)]">{{ $row->employees_count }}</p>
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
