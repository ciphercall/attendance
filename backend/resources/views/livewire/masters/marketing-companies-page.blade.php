<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Master Data"
        title="Companies"
        description="The curated Bangladesh feed and chicks company master the mobile farm, dealer and market forms pick from. Curated rows always win over the same name synced from Sales — a sync can only add, never overwrite."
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

    <div class="ui-kpi-grid xl:grid-cols-6">
        <x-ui.stat-card
            label="Companies"
            :value="number_format($total)"
            :meta="$inactive > 0 ? $inactive.' retired from the pickers' : 'Every company is active'"
            :accent="$inactive > 0 ? 'amber' : 'brand'"
            icon="building"
        />
        <x-ui.stat-card
            label="Feed only"
            :value="number_format($feedOnly)"
            meta="Feed capability, no chicks"
            accent="emerald"
            icon="wheat"
        />
        <x-ui.stat-card
            label="Chicks / hatchery only"
            :value="number_format($chicksOnly)"
            meta="Day-old chicks, no feed"
            accent="violet"
            icon="package"
        />
        <x-ui.stat-card
            label="Feed and chicks"
            :value="number_format($both)"
            meta="Both capabilities confirmed"
            accent="cyan"
            icon="layers"
        />
        <x-ui.stat-card
            label="Curated"
            :value="number_format($curated)"
            meta="From the master list — sync cannot touch"
            accent="emerald"
            icon="badge-check"
        />
        <x-ui.stat-card
            label="From Sales"
            :value="number_format($fromSales)"
            meta="Added by marketing:sync-companies"
            accent="amber"
            icon="send"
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
                        All companies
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
                    <label for="company-search" class="sr-only">Search companies</label>
                    <div class="relative w-full sm:w-80">
                        <x-ui.icon name="search" class="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-[color:var(--ink-3)]" />
                        <input
                            id="company-search"
                            type="search"
                            placeholder="Search companies or brands…"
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
            :columns="10"
            :is-empty="$rows->isEmpty()"
            :loading="true"
            empty-title="No companies match"
            empty-description="Clear the search, or run marketing:sync-companies to fill gaps from Sales."
            empty-icon="building"
        >
            <x-slot:head>
                <tr>
                    <th scope="col" class="w-14">SL</th>
                    <x-zkteco.sortable-th column="name" label="Company" />
                    <th scope="col">Brand / Group</th>
                    <x-zkteco.sortable-th column="category" label="Category" />
                    <th scope="col">Capabilities</th>
                    <x-zkteco.sortable-th column="source" label="Source" />
                    <th scope="col">Status</th>
                    <th scope="col">Notes</th>
                    <x-zkteco.sortable-th column="synced_at" label="Synced" />
                    <th scope="col" class="text-right">Actions</th>
                </tr>
            </x-slot:head>

            @foreach ($rows as $row)
                <tr wire:key="mkt-company-{{ $row->id }}" x-data="{ detail: false }">
                    <td class="font-mono text-xs text-[color:var(--ink-3)]">{{ $row->source_id ?? '—' }}</td>

                    <td>
                        <div class="flex items-center gap-2">
                            <x-ui.avatar :name="$row->name" size="sm" />
                            <div class="min-w-0">
                                <p class="truncate font-semibold text-[color:var(--ink)]">{{ $row->name }}</p>
                                <p class="text-[11px] text-[color:var(--ink-3)]">Master id #{{ $row->id }}</p>
                            </div>
                        </div>
                    </td>

                    <td class="text-[color:var(--ink-2)]">{{ $row->brand ?: '—' }}</td>

                    <td>
                        {{--
                            An @if chain rather than a match expression:
                            each match arm must be a PHP expression, and a
                            component tag is not one, so the directive
                            compiles to literal text and leaks into the cell.
                        --}}
                        @if ($row->category === 'both')
                            <x-zkteco.status-chip variant="info">Both</x-zkteco.status-chip>
                        @elseif ($row->category === 'feed')
                            <x-zkteco.status-chip variant="success">Feed</x-zkteco.status-chip>
                        @elseif ($row->category === 'chicks')
                            <x-zkteco.status-chip variant="info">Chicks</x-zkteco.status-chip>
                        @else
                            <x-zkteco.status-chip>—</x-zkteco.status-chip>
                        @endif
                    </td>

                    <td>
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px] font-semibold">
                            <span @class([
                                'text-[color:var(--success)]' => $row->feed === true,
                                'text-[color:var(--warning)]' => $row->feed === null,
                                'text-[color:var(--ink-3)]' => $row->feed === false,
                            ])>{{ $row->feed === true ? 'Feed ✓' : ($row->feed === null ? 'Feed ?' : 'Feed —') }}</span>
                            <span @class([
                                'text-[color:var(--success)]' => $row->chicks === true,
                                'text-[color:var(--warning)]' => $row->chicks === null,
                                'text-[color:var(--ink-3)]' => $row->chicks === false,
                            ])>{{ $row->chicks === true ? 'Chicks ✓' : ($row->chicks === null ? 'Chicks ?' : 'Chicks —') }}</span>
                            <span @class([
                                'text-[color:var(--success)]' => $row->breeder === true,
                                'text-[color:var(--warning)]' => $row->breeder === null,
                                'text-[color:var(--ink-3)]' => $row->breeder === false,
                            ])>{{ $row->breeder === true ? 'Breeder ✓' : ($row->breeder === null ? 'Breeder ?' : 'Breeder —') }}</span>
                        </div>
                    </td>

                    <td>
                        @if ($row->source === 'manual')
                            <x-zkteco.status-chip variant="success">Curated</x-zkteco.status-chip>
                        @else
                            <x-zkteco.status-chip variant="neutral">Sales</x-zkteco.status-chip>
                        @endif
                    </td>

                    <td>
                        @if ($row->is_active)
                            <x-zkteco.status-chip variant="success">Active</x-zkteco.status-chip>
                        @else
                            <x-zkteco.status-chip variant="danger">Inactive</x-zkteco.status-chip>
                        @endif
                    </td>

                    <td class="max-w-[24rem] truncate text-xs text-[color:var(--ink-2)]" title="{{ $row->notes }}">
                        {{ $row->notes ?: '—' }}
                    </td>

                    <td class="whitespace-nowrap text-xs text-[color:var(--ink-3)]">
                        {{ $row->synced_at?->format('Y-m-d H:i') ?? '—' }}
                    </td>

                    <td class="text-right">
                        <div class="flex justify-end">
                            <x-ui.action-menu label="Company actions">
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
                            <div class="ui-drawer" role="dialog" aria-modal="true" aria-label="Company details">
                                <div class="ui-drawer-header">
                                    <div class="min-w-0">
                                        <p class="ui-section-title">Company</p>
                                        <h2 class="mt-1 text-base font-semibold text-[color:var(--ink)]">{{ $row->name }}</h2>
                                        <p class="mt-0.5 text-xs text-[color:var(--ink-3)]">
                                            {{ $row->source === 'manual' ? 'Curated row — a sync can never overwrite it.' : 'Discovered by marketing:sync-companies.' }}
                                        </p>
                                    </div>
                                    <button type="button" class="ui-icon-btn" x-on:click="detail = false" aria-label="Close panel">
                                        <x-ui.icon name="x" class="h-4 w-4" />
                                    </button>
                                </div>

                                <div class="ui-drawer-body space-y-4">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($row->category === 'both')
                                            <x-ui.badge variant="info">Both</x-ui.badge>
                                        @elseif ($row->category === 'feed')
                                            <x-ui.badge variant="success">Feed</x-ui.badge>
                                        @elseif ($row->category === 'chicks')
                                            <x-ui.badge variant="info">Chicks</x-ui.badge>
                                        @else
                                            <x-ui.badge variant="neutral">No category</x-ui.badge>
                                        @endif

                                        @if ($row->source === 'manual')
                                            <x-ui.badge variant="brand">Curated</x-ui.badge>
                                        @else
                                            <x-ui.badge variant="neutral">From Sales</x-ui.badge>
                                        @endif

                                        @if ($row->is_active)
                                            <x-ui.badge variant="success" dot>Active</x-ui.badge>
                                        @else
                                            <x-ui.badge variant="danger" dot>Inactive</x-ui.badge>
                                        @endif
                                    </div>

                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <x-ui.field label="Master id">
                                            <div class="flex items-center gap-1">
                                                <span class="ui-code">{{ $row->id }}</span>
                                                <x-ui.copy-button :value="$row->id" label="Copy master id" />
                                            </div>
                                        </x-ui.field>

                                        <x-ui.field label="Sales source id" hint="The id the Sales feed assigned, when there is one.">
                                            @if ($row->source_id !== null)
                                                <div class="flex items-center gap-1">
                                                    <span class="ui-code">{{ $row->source_id }}</span>
                                                    <x-ui.copy-button :value="$row->source_id" label="Copy source id" />
                                                </div>
                                            @else
                                                <p class="text-sm text-[color:var(--ink-3)]">Not from Sales</p>
                                            @endif
                                        </x-ui.field>

                                        <x-ui.field label="Brand / group">
                                            <p class="text-sm text-[color:var(--ink)]">{{ $row->brand ?: '—' }}</p>
                                        </x-ui.field>

                                        <x-ui.field label="Notes">
                                            <p class="text-sm text-[color:var(--ink)]">{{ $row->notes ?: '—' }}</p>
                                        </x-ui.field>
                                    </div>

                                    <div>
                                        <p class="ui-section-title">Capabilities</p>
                                        <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">
                                            @foreach ([
                                                ['label' => 'Feed', 'value' => $row->feed],
                                                ['label' => 'Chicks', 'value' => $row->chicks],
                                                ['label' => 'Breeder', 'value' => $row->breeder],
                                            ] as $capability)
                                                <div class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2">
                                                    <p class="text-[11px] font-semibold uppercase tracking-[0.12em] text-[color:var(--ink-3)]">{{ $capability['label'] }}</p>
                                                    @if ($capability['value'] === true)
                                                        <x-ui.badge variant="success" dot class="mt-1">Yes</x-ui.badge>
                                                    @elseif ($capability['value'] === null)
                                                        <x-ui.badge variant="warning" dot class="mt-1">Unknown</x-ui.badge>
                                                    @else
                                                        <x-ui.badge variant="neutral" dot class="mt-1">No</x-ui.badge>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                        <p class="mt-2 text-[11px] text-[color:var(--ink-3)]">
                                            Unknown is left unknown on purpose — the source sheet never said this company does not do it.
                                        </p>
                                    </div>

                                    <div>
                                        <p class="ui-section-title">Sync</p>
                                        <div class="mt-2 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2">
                                            <span class="text-xs text-[color:var(--ink-2)]">Last synced from upstream</span>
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
