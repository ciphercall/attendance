@php
    $filtersSummary = collect([
        $date_from.' → '.$date_to,
        $q !== '' ? 'q='.$q : null,
        $market_id > 0 ? 'market=#'.$market_id : null,
        $status !== 'all' ? 'status='.$status : null,
        $visit_type !== 'all' ? 'type='.$visit_type : null,
        $employee_id > 0 ? 'employee=#'.$employee_id : null,
    ])->filter()->implode(' · ');

    $statusChip = fn (string $value) => match (strtolower($value)) {
        'completed', 'closed' => 'success',
        'in_progress', 'draft' => 'warning',
        'cancelled' => 'danger',
        default => 'info',
    };
    $visitTypes = ['regular', 'order', 'collection', 'technical_support', 'complaint', 'dealer_opening', 'other'];

    $marketLabel = $market_id > 0
        ? (collect($report['markets'])->firstWhere('id', $market_id)['name'] ?? '#'.$market_id)
        : null;

    $tableRows = $report['rows']->take(120);

    $latLngOf = function (array $row): array {
        $raw = (string) ($row['coords'] ?? '');

        if ($raw === '' || $raw === '—') {
            return [null, null];
        }

        $parts = array_map('trim', explode(',', $raw));

        return [
            isset($parts[0]) && is_numeric($parts[0]) ? (float) $parts[0] : null,
            isset($parts[1]) && is_numeric($parts[1]) ? (float) $parts[1] : null,
        ];
    };

    $mapsUrl = function (array $row) use ($latLngOf): ?string {
        [$lat, $lng] = $latLngOf($row);

        if ($lat === null || $lng === null) {
            return null;
        }

        return 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($lat.','.$lng);
    };

    $detailUrl = fn (array $row): ?string => \Illuminate\Support\Facades\Route::has('reports.dealers.visits.show')
        ? route('reports.dealers.visits.show', $row['id'])
        : null;

    $printUrl = fn (array $row): ?string => \Illuminate\Support\Facades\Route::has('reports.dealers.visits.print')
        ? route('reports.dealers.visits.print', $row['id'])
        : null;

    $detailOf = function (array $row) use ($mapsUrl, $detailUrl): array {
        return [
            'title' => $row['party_name'],
            'subtitle' => 'Dealer visit · '.str_replace('_', ' ', $row['visit_type']),
            'fields' => array_values(array_filter([
                ['label' => 'Visit no', 'value' => $row['visit_no']],
                ['label' => 'Date', 'value' => $row['visit_date']],
                ['label' => 'Employee', 'value' => $row['employee_name'] !== '—' ? $row['employee_name'].' (#'.$row['employee_id'].')' : null],
                ['label' => 'Market', 'value' => $row['market_name']],
                ['label' => 'Visit type', 'value' => str_replace('_', ' ', $row['visit_type'])],
                ['label' => 'Check in', 'value' => $row['check_in_at']],
                ['label' => 'Check out', 'value' => $row['check_out_at']],
                ['label' => 'Outcome', 'value' => $row['outcome']],
                ['label' => 'Status', 'value' => $row['status']],
                ['label' => 'Coordinates', 'value' => $row['coords']],
            ], fn (array $field) => filled($field['value']) && $field['value'] !== '—')),
            'maps' => $mapsUrl($row),
            'href' => $detailUrl($row),
            'copy' => implode(' · ', array_values(array_filter([
                $row['visit_no'],
                $row['visit_date'],
                $row['party_name'],
                $row['employee_name'],
                $row['coords'],
            ], fn ($value) => filled($value) && $value !== '—'))),
        ];
    };
@endphp

<div
    class="app-page app-page--flat zk-teco-page zk-fade-in report-page"
    x-data="{
        detail: null,
        filtersOpen: true,
        copyRow(text) {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text);
            }
            window.dispatchEvent(new CustomEvent('toast', { detail: { type: 'success', message: 'Copied to clipboard.' } }));
        }
    }"
    x-init="window.zktecoGoogleMapsKey = {{ Js::from($googleMapsKey) }}; $nextTick(() => window.reportMaps?.initGeo?.({{ Js::from($mapPayload) }}, { elementId: 'dealerVisitsMap', fillColor: '#60a5fa', strokeColor: '#2563eb', lineColor: '#1d4ed8' }))"
    wire:key="dealer-visits-{{ md5(json_encode([$date_from,$date_to,$market_id,$employee_id,$status,$visit_type,$q,$report['kpis']])) }}"
>
    <x-reports.print-header
        title="Dealer Visits"
        subtitle="Dealer visits captured by Attandance_App"
        :filters-summary="$filtersSummary"
        :generated-at="$generatedAt"
    />

    <x-reports.page-heading
        eyebrow="Reports · Dealers"
        title="Dealer Visits"
        description="Trail map and visit grid share the same filters. Check-in GPS preferred, then check-out, then dealer location."
        accent="brand"
    />

    <x-reports.kpi-grid :items="[
        ['label' => 'Visits', 'value' => $report['kpis']['total'], 'meta' => 'in selected range', 'accent' => 'brand', 'icon' => 'clipboard'],
        ['label' => 'On map', 'value' => $report['kpis']['with_geo'], 'meta' => 'usable coordinates', 'accent' => 'cyan', 'icon' => 'map'],
        ['label' => 'Employees', 'value' => $report['kpis']['employees'], 'meta' => 'who visited', 'accent' => 'violet', 'icon' => 'users'],
    ]" />

    <div class="print:hidden">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[color:var(--border)] bg-[color:var(--surface)] px-3 py-1.5 shadow-[var(--shadow-sm)]">
            <span class="ui-section-title">
                <x-ui.icon name="filter" class="h-3.5 w-3.5" />
                Filters &amp; scope
            </span>
            <x-ui.button variant="ghost" size="xs" icon="sliders" x-on:click="filtersOpen = ! filtersOpen" x-bind:aria-expanded="filtersOpen">
                <span x-text="filtersOpen ? 'Hide filters' : 'Show filters'">Hide filters</span>
            </x-ui.button>
        </div>

        <div x-show="filtersOpen" x-collapse>
            <x-reports.filter-bar :grid-url="$gridUrl" reset-action="clearFilters">
                <x-slot:scope>
                    <label class="report-field xl:col-span-4">
                        <span>Market</span>
                        <select wire:model.defer="market_id" class="ui-select">
                            <option value="0">All markets</option>
                            @foreach ($report['markets'] as $market)
                                <option value="{{ $market['id'] }}">{{ $market['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="report-field xl:col-span-4">
                        <span>Status</span>
                        <select wire:model.defer="status" class="ui-select">
                            <option value="all">All</option>
                            <option value="draft">Draft</option>
                            <option value="in_progress">In progress</option>
                            <option value="completed">Completed</option>
                            <option value="cancelled">Cancelled</option>
                        </select>
                    </label>
                    <label class="report-field xl:col-span-4">
                        <span>Visit type</span>
                        <select wire:model.defer="visit_type" class="ui-select">
                            <option value="all">All</option>
                            @foreach ($visitTypes as $type)
                                <option value="{{ $type }}">{{ str_replace('_', ' ', $type) }}</option>
                            @endforeach
                        </select>
                    </label>
                </x-slot:scope>

                <x-slot:who>
                    <x-reports.employee-combobox
                        wire-key="dealer-visits-employee"
                        col-class="md:col-span-2 xl:col-span-6"
                        :show-search-hint="false"
                    />
                    <label class="report-field xl:col-span-3">
                        <span>From</span>
                        <input type="date" wire:model.defer="date_from" class="ui-input">
                    </label>
                    <label class="report-field xl:col-span-3">
                        <span>To</span>
                        <input type="date" wire:model.defer="date_to" class="ui-input">
                    </label>
                </x-slot:who>

                <x-slot:refine>
                    <label class="report-field md:col-span-2 xl:col-span-12">
                        <span>Search</span>
                        <input type="search" wire:model.defer="q" class="ui-input" placeholder="Visit no, dealer, market…">
                    </label>
                </x-slot:refine>

                <x-slot:activeFilters>
                    @if ($employee_id > 0)
                        <x-reports.filter-chip :label="$employee_label !== '' ? $employee_label : 'Employee #'.$employee_id" action="clearFilter('employee')" />
                    @endif
                    @if ($marketLabel !== null)
                        <x-reports.filter-chip :label="'Market: '.$marketLabel" action="clearFilter('market')" />
                    @endif
                    @if ($status !== 'all')
                        <x-reports.filter-chip :label="'Status: '.str_replace('_', ' ', $status)" action="clearFilter('status')" />
                    @endif
                    @if ($visit_type !== 'all')
                        <x-reports.filter-chip :label="'Visit type: '.str_replace('_', ' ', $visit_type)" action="clearFilter('visit_type')" />
                    @endif
                    @if ($q !== '')
                        <x-reports.filter-chip :label="'Search: '.$q" action="clearFilter('q')" />
                    @endif
                </x-slot:activeFilters>
            </x-reports.filter-bar>
        </div>
    </div>

    <div class="ui-map-shell">
        <x-ui.map-toolbar title="Trail map" subtitle="Check-in GPS first, then check-out, then dealer location.">
            <x-slot:actions>
                <x-ui.button variant="secondary" size="xs" icon="crosshairs" class="print:hidden" x-on:click="window.reportMaps.fit('dealerVisitsMap')">Fit</x-ui.button>
                <x-ui.button variant="ghost" size="xs" icon="maximize" class="print:hidden" x-on:click="window.reportMaps.toggleFullscreen('dealerVisitsMap')">Fullscreen</x-ui.button>
            </x-slot:actions>
        </x-ui.map-toolbar>

        <div class="p-3">
            <div id="dealerVisitsMap" class="report-map report-map--full" wire:ignore></div>
            @if ($googleMapsKey === '')
                <x-ui.empty-state
                    class="mt-3"
                    icon="map"
                    title="Google Maps key is not configured"
                    description="Save the key in Settings → Mobile App API, or open /zkteco-ks.php after a GitHub apply."
                />
            @elseif (count($mapPayload) === 0)
                <x-ui.empty-state
                    class="mt-3"
                    icon="map-pin"
                    title="No map points"
                    description="No visit coordinates in this filter set."
                />
            @endif
        </div>

        <div class="ui-map-legend">
            <span class="inline-flex items-center"><span class="ui-map-legend-dot bg-sky-400"></span>Visit marker</span>
            <span class="inline-flex items-center"><span class="ui-map-legend-dot bg-sky-700"></span>Trail line</span>
            <span class="inline-flex items-center gap-1"><x-ui.icon name="info" class="h-3 w-3" />Hover a marker for visit details</span>
        </div>
    </div>

    <x-ui.data-table
        :columns="9"
        :is-empty="$tableRows->isEmpty()"
        :loading="true"
        empty-title="No dealer visits"
        empty-description="No dealer visits match these filters."
        empty-icon="route"
    >
        <x-slot:head>
            <tr>
                <th>Date</th>
                <th>Employee</th>
                <th>Dealer / market</th>
                <th>Photos</th>
                <th>Type</th>
                <th>Check in / out</th>
                <th>Status</th>
                <th>Geo</th>
                <th class="text-right print:hidden">Actions</th>
            </tr>
        </x-slot:head>

        @foreach ($tableRows as $row)
            @php
                [$rowLat, $rowLng] = $latLngOf($row);
                $rowDetail = $detailOf($row);
            @endphp
            <tr wire:key="dealer-visit-row-{{ $row['id'] }}">
                <td class="whitespace-nowrap text-xs">
                    <div>{{ $row['visit_date'] }}</div>
                    <div class="text-[color:var(--ink-3)]">{{ $row['visit_no'] }}</div>
                </td>
                <td>
                    <div>{{ $row['employee_name'] }}</div>
                    <div class="text-xs text-[color:var(--ink-3)]">#{{ $row['employee_id'] }}</div>
                </td>
                <td>
                    <div class="font-medium text-[color:var(--ink)]">{{ $row['party_name'] }}</div>
                    <div class="text-xs text-[color:var(--ink-3)]">{{ $row['market_name'] }}</div>
                </td>
                <td><x-reports.photo-cell :photos="$row['photos']" :label="$row['party_name']" /></td>
                <td class="whitespace-nowrap text-xs capitalize">{{ str_replace('_', ' ', $row['visit_type']) }}</td>
                <td class="whitespace-nowrap text-xs">{{ $row['check_in_at'] }} / {{ $row['check_out_at'] }}</td>
                <td><x-zkteco.status-chip :variant="$statusChip($row['status'])" :dot="false">{{ $row['status'] }}</x-zkteco.status-chip></td>
                <td class="whitespace-nowrap">
                    <x-ui.punch-location
                        :lat="$rowLat"
                        :lng="$rowLng"
                        :coords="$row['coords']"
                        label="Visit location"
                    />
                </td>
                <td class="text-right print:hidden">
                    <x-ui.action-menu>
                        <x-ui.action-menu-item icon="eye" x-on:click="detail = {{ Js::from($rowDetail) }}">View details</x-ui.action-menu-item>
                        @if ($rowDetail['href'])
                            <x-ui.action-menu-item :href="$rowDetail['href']" icon="external-link">Open full record</x-ui.action-menu-item>
                        @endif
                        @if ($printUrl($row))
                            <x-ui.action-menu-item :href="$printUrl($row)" icon="printer" target="_blank" rel="noopener">Print</x-ui.action-menu-item>
                        @else
                            <x-ui.action-menu-item icon="printer" x-on:click="window.print()">Print</x-ui.action-menu-item>
                        @endif
                        @if ($rowDetail['maps'])
                            <x-ui.action-menu-item :href="$rowDetail['maps']" icon="map-pin" target="_blank" rel="noopener">Open in Google Maps</x-ui.action-menu-item>
                        @endif
                        <x-ui.action-menu-item icon="copy" x-on:click="copyRow({{ Js::from($rowDetail['copy']) }})">Copy</x-ui.action-menu-item>
                    </x-ui.action-menu>
                </td>
            </tr>
        @endforeach

        <x-slot:footer>
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-[color:var(--border)] px-4 py-2.5 text-[11px] text-[color:var(--ink-3)] print:hidden">
                <span>Showing first {{ $tableRows->count() }} of {{ $report['total_matched'] }}</span>
                @if ($report['total_matched'] > 120)
                    <a href="{{ $gridUrl }}" target="_blank" rel="noopener" class="font-semibold text-[color:var(--brand)] hover:underline">open full grid</a>
                @endif
            </div>
        </x-slot:footer>
    </x-ui.data-table>

    <template x-if="detail">
        <div class="ui-drawer-overlay" x-on:click.self="detail = null" x-on:keydown.escape.window="detail = null">
            <div class="ui-drawer ui-drawer--wide" role="dialog" aria-modal="true">
                <div class="ui-drawer-header">
                    <div class="min-w-0">
                        <h2 class="text-base font-semibold text-[color:var(--ink)]" x-text="detail.title"></h2>
                        <p class="mt-0.5 text-xs text-[color:var(--ink-3)]" x-text="detail.subtitle"></p>
                    </div>
                    <button type="button" class="ui-icon-btn" x-on:click="detail = null" aria-label="Close details">
                        <x-ui.icon name="x" class="h-4 w-4" />
                    </button>
                </div>

                <div class="ui-drawer-body">
                    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <template x-for="field in detail.fields" :key="field.label">
                            <div class="min-w-0">
                                <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]" x-text="field.label"></dt>
                                <dd class="mt-0.5 text-sm text-[color:var(--ink)]" x-text="field.value"></dd>
                            </div>
                        </template>
                    </dl>
                </div>

                <div class="ui-drawer-footer flex flex-wrap items-center justify-end gap-2">
                    <button type="button" class="ui-btn-secondary ui-btn-sm" x-on:click="copyRow(detail.copy)">
                        <x-ui.icon name="copy" class="h-3.5 w-3.5" />
                        Copy details
                    </button>
                    <a x-show="detail.href" x-bind:href="detail.href" class="ui-btn-secondary ui-btn-sm">
                        <x-ui.icon name="external-link" class="h-3.5 w-3.5" />
                        Open full record
                    </a>
                    <a x-show="detail.maps" x-bind:href="detail.maps" target="_blank" rel="noopener" class="ui-btn-primary ui-btn-sm">
                        <x-ui.icon name="map-pin" class="h-3.5 w-3.5" />
                        Open in Google Maps
                    </a>
                </div>
            </div>
        </div>
    </template>

    <x-reports.print-signatures />
</div>
