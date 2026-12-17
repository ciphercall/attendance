@php
    use App\Support\Marketing\FarmType;

    $filtersSummary = collect([
        $q !== '' ? 'q='.$q : null,
        $status !== 'all' ? 'status='.$status : null,
        $market_id > 0 ? 'market=#'.$market_id : null,
        $zone_id > 0 ? 'zone=#'.$zone_id : null,
        $visit_type !== 'all' ? 'farm_type='.FarmType::label($visit_type, 'not set') : null,
        $farm_type !== 'all' ? 'category='.$farm_type : null,
        $employee_id > 0 ? 'employee=#'.$employee_id : null,
    ])->filter()->implode(' · ');

    $farmTypeOptions = $report['visit_types'] ?? FarmType::options();
    $farmTypeLabel = fn (string $value): string => FarmType::label($value === 'none' ? null : $value, 'Not set');
    $farmTypeChip = fn (?string $value) => FarmType::badgeTone($value);

    $statusChip = fn (string $value) => match (strtolower($value)) {
        'active' => 'success',
        'inactive' => 'neutral',
        'prospect' => 'warning',
        default => 'info',
    };

    $normalizer = app(\App\Services\Geo\AddressNormalizer::class);

    $tableRows = $report['rows'];

    $sectorOf = fn (array $row): string => $row['sector_name'] !== '—'
        ? ($row['sector_code'] !== null ? $row['sector_name'].' ('.$row['sector_code'].')' : $row['sector_name'])
        : '—';

    $mapsUrl = function (array $row): ?string {
        if (! is_numeric($row['lat'] ?? null) || ! is_numeric($row['lng'] ?? null)) {
            return null;
        }

        return 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($row['lat'].','.$row['lng']);
    };

    $detailUrl = fn (array $row): ?string => \Illuminate\Support\Facades\Route::has('reports.farms.show')
        ? route('reports.farms.show', $row['id'])
        : null;

    $detailOf = function (array $row) use ($normalizer, $sectorOf, $mapsUrl, $detailUrl): array {
        return [
            'title' => $row['name'],
            'subtitle' => 'Farm · '.$row['status'],
            'fields' => array_values(array_filter([
                ['label' => 'Contact', 'value' => $row['contact_person']],
                ['label' => 'Phone', 'value' => $row['phone']],
                ['label' => 'Status', 'value' => $row['status']],
                ['label' => 'Market', 'value' => $row['market_name']],
                ['label' => 'Zone', 'value' => $row['zone_name']],
                ['label' => 'Company', 'value' => $row['company_name']],
                ['label' => 'Sector', 'value' => $sectorOf($row)],
                ['label' => 'Farm type', 'value' => $row['visit_type']],
                ['label' => 'Farm category', 'value' => $row['farm_type']],
                ['label' => 'Capacity', 'value' => $row['capacity']],
                ['label' => 'Owner', 'value' => $row['owner_name']],
                ['label' => 'Address', 'value' => $normalizer->clean($row['address']) ?? $row['coords']],
                ['label' => 'Coordinates', 'value' => $row['coords']],
            ], fn (array $field) => filled($field['value']) && $field['value'] !== '—')),
            'maps' => $mapsUrl($row),
            'href' => $detailUrl($row),
            'copy' => implode(' · ', array_values(array_filter([
                $row['name'],
                $row['phone'],
                $row['market_name'],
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
>
    <x-reports.print-header
        title="Farms"
        subtitle="Farm master list from Attandance_App"
        :filters-summary="$filtersSummary"
        :generated-at="$generatedAt"
    />

    <x-reports.page-heading
        eyebrow="Reports · Farms"
        title="Farms"
        description="Every farm on the roster. Filters apply to the grid below."
        accent="emerald"
    />

    <x-reports.kpi-grid :items="[
        ['label' => 'Farms', 'value' => $report['kpis']['total'], 'meta' => 'matching filters', 'accent' => 'emerald', 'icon' => 'clipboard'],
        ['label' => 'Active', 'value' => $report['kpis']['active'], 'meta' => 'status=active', 'accent' => 'brand', 'icon' => 'check'],
        ['label' => 'With GPS', 'value' => $report['kpis']['with_coords'], 'meta' => 'lat/lng captured', 'accent' => 'cyan', 'icon' => 'crosshairs'],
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
                            <option value="all">All categories</option>
                            @foreach ($report['farm_types'] as $value)
                                <option value="{{ $value }}">{{ $value }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="report-field xl:col-span-3">
                        <span>Status</span>
                        <select wire:model.defer="status" class="ui-select">
                            <option value="all">All</option>
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                            <option value="prospect">Prospect</option>
                        </select>
                    </label>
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
                        <select wire:model.defer="zone_id" class="ui-select">
                            <option value="0">All zones</option>
                            @foreach ($report['zones'] as $zone)
                                <option value="{{ $zone['id'] }}">{{ $zone['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                </x-slot:scope>

                <x-slot:who>
                    <x-reports.employee-combobox
                        wire-key="farms-employee"
                        col-class="md:col-span-2 xl:col-span-6"
                        :show-search-hint="false"
                    />
                    <label class="report-field md:col-span-2 xl:col-span-6">
                        <span>Search</span>
                        <input type="search" wire:model.defer="q" class="ui-input" placeholder="Name, phone, contact…">
                    </label>
                </x-slot:who>

                <x-slot:activeFilters>
                    @if ($employee_id > 0)
                        <x-reports.filter-chip :label="$employee_label !== '' ? $employee_label : 'Employee #'.$employee_id" action="clearFilter('employee')" />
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
                    @if ($market_id > 0)
                        <x-reports.filter-chip :label="'Market #'.$market_id" action="clearFilter('market')" />
                    @endif
                    @if ($zone_id > 0)
                        <x-reports.filter-chip :label="'Zone #'.$zone_id" action="clearFilter('zone')" />
                    @endif
                    @if ($q !== '')
                        <x-reports.filter-chip :label="'Search: '.$q" action="clearFilter('q')" />
                    @endif
                </x-slot:activeFilters>
            </x-reports.filter-bar>
        </div>
    </div>

    <x-ui.data-table
        :columns="12"
        :is-empty="$tableRows->isEmpty()"
        :loading="true"
        empty-title="No farms"
        empty-description="No farms match these filters."
        empty-icon="wheat"
    >
        <x-slot:head>
            <tr>
                <th class="w-8 print:hidden"><span class="sr-only">Expand</span></th>
                <th>Farm</th>
                <th>Photos</th>
                <th>Phone</th>
                <th>Market</th>
                <th>Zone</th>
                <th>Company / Sector</th>
                <th>Farm type</th>
                <th>Category / capacity</th>
                <th>Owner</th>
                <th>Status</th>
                <th class="text-right print:hidden">Actions</th>
            </tr>
        </x-slot:head>

        @foreach ($tableRows as $row)
            @php
                $rowDetail = $detailOf($row);
                $isExpanded = in_array($row['id'], $expandedRows, true);
            @endphp
            <tr wire:key="farm-row-{{ $row['id'] }}">
                <td class="print:hidden">
                    <button
                        type="button"
                        class="ui-icon-btn"
                        wire:click="toggleRow({{ $row['id'] }})"
                        aria-expanded="{{ $isExpanded ? 'true' : 'false' }}"
                        aria-label="{{ $isExpanded ? 'Collapse' : 'Expand' }} {{ $row['name'] }}"
                    >
                        <x-ui.icon name="chevron-right" class="h-4 w-4 transition-transform {{ $isExpanded ? 'rotate-90' : '' }}" />
                    </button>
                </td>
                <td>
                    <div class="font-medium text-[color:var(--ink)]">{{ $row['name'] }}</div>
                    <div class="text-xs text-[color:var(--ink-3)]">{{ $row['contact_person'] }}</div>
                </td>
                <td><x-reports.photo-cell :photos="$row['photos']" :label="$row['name']" /></td>
                <td class="whitespace-nowrap text-xs">{{ $row['phone'] }}</td>
                <td>{{ $row['market_name'] }}</td>
                <td>{{ $row['zone_name'] }}</td>
                <td>
                    <div>{{ $row['company_name'] }}</div>
                    @if ($row['sector_name'] !== '—')
                        <div class="text-xs text-[color:var(--ink-3)]">{{ $sectorOf($row) }}</div>
                    @endif
                </td>
                <td class="whitespace-nowrap">
                    <x-zkteco.status-chip :variant="$farmTypeChip($row['visit_type_raw'])" :dot="false">{{ $row['visit_type'] }}</x-zkteco.status-chip>
                </td>
                <td class="text-xs">
                    <div>{{ $row['farm_type'] }}</div>
                    @if ($row['capacity'] !== '—')
                        <div class="text-[color:var(--ink-3)]">Cap {{ $row['capacity'] }}</div>
                    @endif
                </td>
                <td>
                    <div>{{ $row['owner_name'] }}</div>
                    @if ($row['owner_employee_id'] > 0)
                        <div class="text-xs text-[color:var(--ink-3)]">#{{ $row['owner_employee_id'] }}</div>
                    @endif
                </td>
                <td><x-zkteco.status-chip :variant="$statusChip($row['status'])" :dot="false">{{ $row['status'] }}</x-zkteco.status-chip></td>
                <td class="text-right print:hidden">
                    <x-ui.action-menu>
                        <x-ui.action-menu-item icon="eye" x-on:click="detail = {{ Js::from($rowDetail) }}">View details</x-ui.action-menu-item>
                        @if ($rowDetail['href'])
                            <x-ui.action-menu-item :href="$rowDetail['href']" icon="external-link">Open full record</x-ui.action-menu-item>
                        @endif
                        <x-ui.action-menu-item icon="printer" x-on:click="window.print()">Print</x-ui.action-menu-item>
                        @if ($rowDetail['maps'])
                            <x-ui.action-menu-item :href="$rowDetail['maps']" icon="map-pin" target="_blank" rel="noopener">Open in Google Maps</x-ui.action-menu-item>
                        @endif
                        <x-ui.action-menu-item icon="copy" x-on:click="copyRow({{ Js::from($rowDetail['copy']) }})">Copy</x-ui.action-menu-item>
                    </x-ui.action-menu>
                </td>
            </tr>
            @if ($isExpanded)
                <tr wire:key="farm-detail-{{ $row['id'] }}" class="print:hidden">
                    <td colspan="12" class="p-0">
                        <x-reports.farm-quick-detail :detail="$row['detail'] ?? []" :farm-type="$row['visit_type_raw']" />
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
