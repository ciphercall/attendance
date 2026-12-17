<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Master Data"
        title="ERP Departments"
        description="Departments mirrored from the ERP. Designations hang off these, which is what resolves an employee's department on their profile."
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
            label="Departments"
            :value="number_format($total)"
            meta="Mirrored from the ERP org chart"
            accent="brand"
            icon="building"
        />
        <x-ui.stat-card
            label="With designations"
            :value="number_format(max($total - $empty, 0))"
            meta="A designation maps an employee here"
            accent="emerald"
            icon="briefcase"
        />
        <x-ui.stat-card
            label="Without designations"
            :value="number_format($empty)"
            :meta="$empty > 0 ? 'No designation maps to these, so an employee can end up with a blank department.' : 'Every department has at least one designation.'"
            :accent="$empty > 0 ? 'amber' : 'emerald'"
            icon="alert-triangle"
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
                        <x-ui.icon name="building" class="h-4 w-4 text-[color:var(--brand)]" />
                        All departments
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
                    <label for="department-search" class="sr-only">Search departments</label>
                    <div class="relative w-full sm:w-72">
                        <x-ui.icon name="search" class="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-[color:var(--ink-3)]" />
                        <input
                            id="department-search"
                            type="search"
                            placeholder="Search departments…"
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
            :columns="4"
            :is-empty="$rows->isEmpty()"
            :loading="true"
            empty-title="No departments yet"
            empty-description="Run the ERP sync above to pull departments from the ERP."
            empty-icon="building"
        >
            <x-slot:head>
                <tr>
                    <x-zkteco.sortable-th column="name" label="Department" />
                    <x-zkteco.sortable-th column="designations_count" label="Designations" />
                    <x-zkteco.sortable-th column="synced_at" label="Last synced" />
                    <th scope="col" class="text-right">Actions</th>
                </tr>
            </x-slot:head>

            @foreach ($rows as $row)
                <tr wire:key="department-{{ $row->id }}" x-data="{ detail: false }">
                    <td>
                        <div class="min-w-0">
                            <p class="truncate font-semibold text-[color:var(--ink)]">{{ $row->name }}</p>
                            <p class="text-[11px] text-[color:var(--ink-3)]">ERP department #{{ $row->id }}</p>
                        </div>
                    </td>

                    <td>
                        @if ($row->designations_count > 0)
                            <x-zkteco.status-chip variant="success">{{ $row->designations_count }}</x-zkteco.status-chip>
                        @else
                            <x-zkteco.status-chip variant="warning">None</x-zkteco.status-chip>
                        @endif
                    </td>

                    <td class="whitespace-nowrap text-xs text-[color:var(--ink-3)]">
                        {{ $row->synced_at?->format('Y-m-d H:i') ?? '—' }}
                    </td>

                    <td class="text-right">
                        <div class="flex justify-end">
                            <x-ui.action-menu label="Department actions">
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
                            <div class="ui-drawer" role="dialog" aria-modal="true" aria-label="ERP department details">
                                <div class="ui-drawer-header">
                                    <div class="min-w-0">
                                        <p class="ui-section-title">ERP department</p>
                                        <h2 class="mt-1 text-base font-semibold text-[color:var(--ink)]">{{ $row->name }}</h2>
                                        <p class="mt-0.5 text-xs text-[color:var(--ink-3)]">
                                            Designations point at this row; an employee's department resolves through theirs.
                                        </p>
                                    </div>
                                    <button type="button" class="ui-icon-btn" x-on:click="detail = false" aria-label="Close panel">
                                        <x-ui.icon name="x" class="h-4 w-4" />
                                    </button>
                                </div>

                                <div class="ui-drawer-body space-y-4">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($row->designations_count > 0)
                                            <x-ui.badge variant="success" dot>{{ $row->designations_count }} designations</x-ui.badge>
                                        @else
                                            <x-ui.badge variant="warning" dot>No designations</x-ui.badge>
                                        @endif
                                    </div>

                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <x-ui.field label="Department">
                                            <p class="text-sm text-[color:var(--ink)]">{{ $row->name }}</p>
                                        </x-ui.field>

                                        <x-ui.field label="ERP row id" hint="Internal to this application — never shown to the ERP.">
                                            <div class="flex items-center gap-1">
                                                <span class="ui-code">{{ $row->id }}</span>
                                                <x-ui.copy-button :value="$row->id" label="Copy ERP row id" />
                                            </div>
                                        </x-ui.field>

                                        <x-ui.field label="Designations" hint="A designation with no department leaves the employee's department blank.">
                                            <p class="text-sm tabular-nums text-[color:var(--ink)]">{{ $row->designations_count }}</p>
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
