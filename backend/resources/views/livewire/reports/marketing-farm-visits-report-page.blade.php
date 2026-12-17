@php
    use App\Support\Marketing\FarmType;

    $filtersSummary = collect([
        $date_from.' → '.$date_to,
        $q !== '' ? 'q='.$q : null,
        $market_id > 0 ? 'market=#'.$market_id : null,
        $survey_type !== 'all' ? 'type='.$survey_type : null,
        $status !== 'all' ? 'status='.$status : null,
        $visit_type !== 'all' ? 'farm_type='.FarmType::label($visit_type === 'none' ? null : $visit_type, 'not set') : null,
        $farm_type !== 'all' ? 'category='.$farm_type : null,
        $zone !== 'all' ? 'zone='.$zone : null,
        $geo !== 'all' ? 'geo='.$geo : null,
        $employee_id > 0 ? 'employee=#'.$employee_id : null,
    ])->filter()->implode(' · ');

    $farmTypeOptions = $report['visit_types'] ?? FarmType::options();
    $farmTypeLabel = fn (string $value): string => FarmType::label($value === 'none' ? null : $value, 'Not set');
    $farmTypeChip = fn (?string $value) => FarmType::badgeTone($value);

    $statusChip = fn (string $value) => match (strtolower($value)) {
        'completed', 'closed' => 'success',
        'in_progress', 'draft' => 'warning',
        'cancelled' => 'danger',
        default => 'info',
    };

    $marketLabel = $market_id > 0
        ? (collect($report['markets'])->firstWhere('id', $market_id)['name'] ?? '#'.$market_id)
        : null;

    $tableRows = $tableRows ?? $report['rows']->take(120);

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

    $detailUrl = fn (array $row): ?string => \Illuminate\Support\Facades\Route::has('reports.farms.visits.show')
        ? route('reports.farms.visits.show', $row['id'])
        : null;

    $printUrl = fn (array $row): ?string => \Illuminate\Support\Facades\Route::has('reports.farms.visits.print')
        ? route('reports.farms.visits.print', $row['id'])
        : null;

    $detailOf = function (array $row) use ($mapsUrl, $detailUrl, $printUrl): array {
        $detail = $row['detail'] ?? [];

        return [
            'title' => $row['party_name'],
            'subtitle' => 'Farm visit · '.str_replace('_', ' ', $row['survey_type']),
            'fields' => array_values(array_filter([
                ['label' => 'Date', 'value' => $row['survey_date']],
                ['label' => 'Employee', 'value' => $row['employee_name'] !== '—' ? $row['employee_name'].' (#'.$row['employee_id'].')' : null],
                ['label' => 'Market', 'value' => $row['market_name']],
                ['label' => 'Dealer', 'value' => $row['dealer_name']],
                ['label' => 'Survey type', 'value' => str_replace('_', ' ', $row['survey_type'])],
                ['label' => 'Farm type', 'value' => $row['visit_type']],
                ['label' => 'Farm category', 'value' => $row['farm_type']],
                ['label' => 'Summary', 'value' => $row['summary']],
                ['label' => 'Status', 'value' => $row['status']],
                ['label' => 'Coordinates', 'value' => $row['coords']],
            ], fn (array $field) => filled($field['value']) && $field['value'] !== '—')),

            // Same grouped list the print page renders — see FarmVisitReportFields.
            'sections' => $detail['sections'] ?? [],
            'header' => $detail['header'] ?? [],
            'photos' => array_values(array_filter(
                $detail['photos'] ?? [],
                fn ($photo) => filled($photo['url'] ?? null)
            )),
            'photoCount' => (int) ($detail['photo_count'] ?? 0),

            'date' => $row['survey_date'],
            'status' => $row['status'],
            'employee' => $row['employee_name'] !== '—' ? $row['employee_name'].' (#'.$row['employee_id'].')' : null,

            'maps' => $mapsUrl($row),
            'href' => $detailUrl($row),
            'print' => $printUrl($row),
            'copy' => implode("\n", array_values(array_filter(array_map(
                fn (array $field) => $field['value'] !== '—' ? $field['label'].': '.$field['value'] : null,
                $detail['flat'] ?? []
            )))),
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
    x-init="window.zktecoGoogleMapsKey = {{ Js::from($googleMapsKey) }}; $nextTick(() => window.reportMaps?.initGeo?.({{ Js::from($mapPayload) }}, { elementId: 'farmVisitsMap', fillColor: '#34d399', strokeColor: '#059669', lineColor: '#047857' }))"
    wire:key="farm-visits-{{ md5(json_encode([$date_from,$date_to,$market_id,$employee_id,$survey_type,$status,$farm_type,$visit_type,$zone,$geo,$q,$report['kpis']])) }}"
>
    <x-reports.print-header
        title="Farm Visits"
        subtitle="Farm visit reports from Attandance_App"
        :filters-summary="$filtersSummary"
        :generated-at="$generatedAt"
    />

    <x-reports.page-heading
        eyebrow="Reports · Farms"
        title="Farm Visits"
        description="Trail map and visit grid share the same filters. Linked visit GPS preferred, then farm location."
        accent="emerald"
    />

    <x-reports.kpi-grid :items="[
        ['label' => 'Visit reports', 'value' => $report['kpis']['total'], 'meta' => 'in selected range', 'accent' => 'emerald', 'icon' => 'clipboard'],
        ['label' => 'On map', 'value' => $report['kpis']['with_geo'], 'meta' => 'usable coordinates', 'accent' => 'cyan', 'icon' => 'map'],
        ['label' => 'Farms', 'value' => $report['kpis']['farms'], 'meta' => 'unique farms', 'accent' => 'brand', 'icon' => 'users'],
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
                    <label class="report-field xl:col-span-3">
                        <span>Market</span>
                        <select wire:model.defer="market_id" class="ui-select">
                            <option value="0">All markets</option>
                            @foreach ($report['markets'] as $market)
                                <option value="{{ $market['id'] }}">{{ $market['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="report-field xl:col-span-3">
                        <span>Zone</span>
                        <select wire:model.defer="zone" class="ui-select">
                            <option value="all">All zones</option>
                            @foreach ($report['zones'] as $value)
                                <option value="{{ $value }}">{{ $value }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="report-field xl:col-span-3">
                        <span>Survey type</span>
                        <select wire:model.defer="survey_type" class="ui-select">
                            <option value="all">All types</option>
                            @foreach ($report['survey_types'] as $value)
                                <option value="{{ $value }}">{{ $value }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="report-field xl:col-span-3">
                        <span>Farm type</span>
                        <select wire:model.defer="visit_type" class="ui-select">
                            @foreach ($farmTypeOptions as $option)
                                <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="report-field xl:col-span-3">
                        <span>Farm category</span>
                        <select wire:model.defer="farm_type" class="ui-select">
                            <option value="all">All farm categories</option>
                            @foreach ($report['farm_types'] as $value)
                                <option value="{{ $value }}">{{ $value }}</option>
                            @endforeach
                        </select>
                    </label>
                </x-slot:scope>

                <x-slot:who>
                    <x-reports.employee-combobox
                        wire-key="farm-visits-employee"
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
                    <label class="report-field xl:col-span-3">
                        <span>Status</span>
                        <select wire:model.defer="status" class="ui-select">
                            <option value="all">All statuses</option>
                            @foreach ($report['statuses'] as $value)
                                <option value="{{ $value }}">{{ $value }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="report-field xl:col-span-3">
                        <span>Geo</span>
                        <select wire:model.defer="geo" class="ui-select">
                            <option value="all">All rows</option>
                            <option value="with">With coordinates</option>
                            <option value="without">Without coordinates</option>
                        </select>
                    </label>
                    <label class="report-field md:col-span-2 xl:col-span-6">
                        <span>Search</span>
                        <input type="search" wire:model.defer="q" class="ui-input" placeholder="Farm, dealer, breed…">
                    </label>
                </x-slot:refine>

                <x-slot:activeFilters>
                    @if ($employee_id > 0)
                        <x-reports.filter-chip :label="$employee_label !== '' ? $employee_label : 'Employee #'.$employee_id" action="clearFilter('employee')" />
                    @endif
                    @if ($marketLabel !== null)
                        <x-reports.filter-chip :label="'Market: '.$marketLabel" action="clearFilter('market')" />
                    @endif
                    @if ($zone !== 'all')
                        <x-reports.filter-chip :label="'Zone: '.$zone" action="clearFilter('zone')" />
                    @endif
                    @if ($survey_type !== 'all')
                        <x-reports.filter-chip :label="'Survey type: '.$survey_type" action="clearFilter('survey_type')" />
                    @endif
                    @if ($visit_type !== 'all')
                        <x-reports.filter-chip :label="'Farm type: '.$farmTypeLabel($visit_type)" action="clearFilter('visit_type')" />
                    @endif
                    @if ($farm_type !== 'all')
                        <x-reports.filter-chip :label="'Farm category: '.$farm_type" action="clearFilter('farm_type')" />
                    @endif
                    @if ($status !== 'all')
                        <x-reports.filter-chip :label="'Status: '.$status" action="clearFilter('status')" />
                    @endif
                    @if ($geo !== 'all')
                        <x-reports.filter-chip :label="'Geo: '.$geo" action="clearFilter('geo')" />
                    @endif
                    @if ($q !== '')
                        <x-reports.filter-chip :label="'Search: '.$q" action="clearFilter('q')" />
                    @endif
                </x-slot:activeFilters>
            </x-reports.filter-bar>
        </div>
    </div>

    <div class="ui-map-shell">
        <x-ui.map-toolbar title="Trail map" subtitle="Linked visit GPS first, then the farm location.">
            <x-slot:actions>
                <x-ui.button variant="secondary" size="xs" icon="crosshairs" class="print:hidden" x-on:click="window.reportMaps.fit('farmVisitsMap')">Fit</x-ui.button>
                <x-ui.button variant="ghost" size="xs" icon="maximize" class="print:hidden" x-on:click="window.reportMaps.toggleFullscreen('farmVisitsMap')">Fullscreen</x-ui.button>
            </x-slot:actions>
        </x-ui.map-toolbar>

        <div class="p-3">
            <div id="farmVisitsMap" class="report-map report-map--full" wire:ignore></div>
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
            <span class="inline-flex items-center"><span class="ui-map-legend-dot bg-emerald-400"></span>Visit marker</span>
            <span class="inline-flex items-center"><span class="ui-map-legend-dot bg-emerald-700"></span>Trail line</span>
            <span class="inline-flex items-center gap-1"><x-ui.icon name="info" class="h-3 w-3" />Hover a marker for visit details</span>
        </div>
    </div>

    <x-ui.data-table
        :columns="11"
        :is-empty="$tableRows->isEmpty()"
        :loading="true"
        empty-title="No farm visits"
        empty-description="No farm visit reports match these filters."
        empty-icon="wheat"
    >
        <x-slot:head>
            <tr>
                <th class="w-8 print:hidden"><span class="sr-only">Expand</span></th>
                <th>Date</th>
                <th>Employee</th>
                <th>Farm / market</th>
                <th>Photos</th>
                <th>Type</th>
                <th>Farm type</th>
                <th>Summary</th>
                <th>Status</th>
                <th>Geo</th>
                <th class="text-right print:hidden">Actions</th>
            </tr>
        </x-slot:head>

        @foreach ($tableRows as $row)
            @php
                [$rowLat, $rowLng] = $latLngOf($row);
                $rowDetail = $detailOf($row);
                $isExpanded = in_array($row['id'], $expandedRows, true);
            @endphp
            <tr wire:key="farm-visit-row-{{ $row['id'] }}">
                <td class="print:hidden">
                    <button
                        type="button"
                        class="ui-icon-btn"
                        wire:click="toggleRow({{ $row['id'] }})"
                        aria-expanded="{{ $isExpanded ? 'true' : 'false' }}"
                        aria-label="{{ $isExpanded ? 'Collapse' : 'Expand' }} visit {{ $row['id'] }}"
                    >
                        <x-ui.icon name="chevron-right" class="h-4 w-4 transition-transform {{ $isExpanded ? 'rotate-90' : '' }}" />
                    </button>
                </td>
                <td class="whitespace-nowrap text-xs">{{ $row['survey_date'] }}</td>
                <td>
                    <div>{{ $row['employee_name'] }}</div>
                    <div class="text-xs text-[color:var(--ink-3)]">#{{ $row['employee_id'] }}</div>
                </td>
                <td>
                    <div class="font-medium text-[color:var(--ink)]">{{ $row['party_name'] }}</div>
                    <div class="text-xs text-[color:var(--ink-3)]">{{ $row['market_name'] }}{{ $row['dealer_name'] !== '—' ? ' · '.$row['dealer_name'] : '' }}</div>
                </td>
                <td><x-reports.photo-cell :photos="$row['photos']" :label="$row['party_name']" /></td>
                <td class="whitespace-nowrap text-xs capitalize">{{ str_replace('_', ' ', $row['survey_type']) }}</td>
                <td class="whitespace-nowrap">
                    <x-zkteco.status-chip :variant="$farmTypeChip($row['visit_type_raw'])" :dot="false">{{ $row['visit_type'] }}</x-zkteco.status-chip>
                    <div class="mt-0.5 text-[11px] text-[color:var(--ink-3)]">{{ $row['farm_type'] }}</div>
                </td>
                <td class="max-w-[18rem] text-xs" title="{{ $row['summary'] }}">{{ $row['summary'] }}</td>
                <td><x-zkteco.status-chip :variant="$statusChip($row['status'])" :dot="false">{{ $row['status'] }}</x-zkteco.status-chip></td>
                <td class="whitespace-nowrap">
                    <x-ui.punch-location
                        :lat="$rowLat"
                        :lng="$rowLng"
                        :coords="$row['coords']"
                        label="Farm visit location"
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
            @if ($isExpanded)
                <tr wire:key="farm-visit-detail-{{ $row['id'] }}" class="print:hidden">
                    <td colspan="11" class="p-0">
                        <x-reports.farm-visit-quick-detail :detail="$row['detail'] ?? []" :farm-type="$row['visit_type_raw']" />
                    </td>
                </tr>
            @endif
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

                <div class="ui-drawer-body space-y-4">
                    {{-- At-a-glance strip: the four values an operator checks first. --}}
                    <div class="grid grid-cols-2 gap-3 rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] p-3">
                        <template x-for="item in detail.header" :key="'h-'+item.label">
                            <div class="min-w-0">
                                <div class="text-[10px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]" x-text="item.label"></div>
                                <div class="truncate text-sm font-medium text-[color:var(--ink)]" x-text="item.value" x-bind:title="item.value"></div>
                            </div>
                        </template>
                    </div>

                    {{-- One card per print-page section: same titles, same labels, same order. --}}
                    <template x-for="section in detail.sections" :key="section.title">
                        <section class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface)]">
                            <header class="flex items-center gap-2 border-b border-[color:var(--border)] px-3 py-2">
                                <span class="h-1.5 w-1.5 rounded-full bg-[color:var(--brand)]"></span>
                                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-2)]" x-text="section.title"></h3>
                            </header>
                            <dl class="grid grid-cols-1 gap-x-6 gap-y-3 px-3 py-3 sm:grid-cols-2">
                                <template x-for="row in section.rows" :key="section.title + '-' + row.label">
                                    <div class="min-w-0" x-bind:class="row.long ? 'sm:col-span-2' : ''">
                                        <dt class="text-[10px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]" x-text="row.label"></dt>
                                        <dd class="mt-0.5 text-sm leading-relaxed text-[color:var(--ink)]"
                                            x-bind:class="row.long ? 'whitespace-pre-line' : 'break-words'"
                                            x-text="row.value"></dd>
                                    </div>
                                </template>
                            </dl>
                        </section>
                    </template>

                    <template x-if="detail.photos.length > 0">
                        <section class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface)]">
                            <header class="flex items-center justify-between border-b border-[color:var(--border)] px-3 py-2">
                                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-2)]">Photos</h3>
                                <span class="text-[11px] text-[color:var(--ink-3)]"
                                      x-show="detail.photoCount > detail.photos.length"
                                      x-text="'showing ' + detail.photos.length + ' of ' + detail.photoCount"></span>
                            </header>
                            <div class="flex flex-wrap gap-2 p-3">
                                <template x-for="photo in detail.photos" :key="photo.url">
                                    <a x-bind:href="photo.url" target="_blank" rel="noopener"
                                       class="block h-20 w-20 overflow-hidden rounded-lg border border-[color:var(--border)] transition hover:border-[color:var(--brand)]"
                                       x-bind:title="photo.caption || 'Photo'">
                                        <img x-bind:src="photo.url" x-bind:alt="photo.caption || 'Photo'" loading="lazy" class="h-full w-full object-cover">
                                    </a>
                                </template>
                            </div>
                        </section>
                    </template>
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
                    <a x-show="detail.maps" x-bind:href="detail.maps" target="_blank" rel="noopener" class="ui-btn-secondary ui-btn-sm">
                        <x-ui.icon name="map-pin" class="h-3.5 w-3.5" />
                        Google Maps
                    </a>
                    <a x-show="detail.print" x-bind:href="detail.print" target="_blank" rel="noopener" class="ui-btn-primary ui-btn-sm">
                        <x-ui.icon name="printer" class="h-3.5 w-3.5" />
                        Print
                    </a>
                </div>
            </div>
        </div>
    </template>

    <x-reports.print-signatures />
</div>
