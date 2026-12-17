@php
    $sectorLabel = function (int $id) use ($sectors): string {
        $sector = $sectors->firstWhere('id', $id);
        if ($sector === null) {
            return '—';
        }

        $code = $sector->sector_code;

        return (string) $sector->name.(is_numeric($code) && (int) $code > 0 ? ' ('.(int) $code.')' : '');
    };

    $filtersSummary = collect([
        $date_from.' → '.$date_to,
        $time_from !== '' ? 'from '.$time_from : null,
        $time_to !== '' ? 'until '.$time_to : null,
        $employee_label !== '' ? 'user='.$employee_label : ($employee_id > 0 ? 'employee=#'.$employee_id : 'all users'),
        $source !== 'all' ? 'source='.$source : null,
        $sector_id > 0 ? 'sector='.$sectorLabel($sector_id) : null,
        $department_id > 0 ? 'department='.($departments->firstWhere('id', $department_id)?->name ?? '#'.$department_id) : null,
        $designation_id > 0 ? 'designation='.($designations->firstWhere('id', $designation_id)?->name ?? '#'.$designation_id) : null,
        $device_id !== '' ? 'device='.$device_id : null,
        $max_accuracy_m !== '' ? 'acc≤'.$max_accuracy_m.'m' : null,
        $q !== '' ? 'q='.$q : null,
    ])->filter()->implode(' · ');

    $sourceChip = fn (string $value) => match ($value) {
        'foreground' => 'success',
        'background' => 'info',
        'fcm_wake' => 'warning',
        default => 'info',
    };

    $activeFilterCount = collect([
        $employee_id > 0,
        $sector_id > 0,
        $department_id > 0,
        $designation_id > 0,
        $device_id !== '',
        $time_from !== '',
        $time_to !== '',
        $source !== 'all',
        $max_accuracy_m !== '',
        $q !== '',
    ])->filter()->count();

    // One legend chip per user present in the filtered trail.
    $trailGroups = collect($report['trail'])
        ->groupBy('group')
        ->map(fn ($points, $pin): array => [
            'pin' => (int) $pin,
            'label' => (string) ($points->first()['label'] ?? 'Employee #'.$pin),
            'count' => $points->count(),
        ])
        ->sortByDesc('count')
        ->values();

    $normalizer = app(\App\Services\Geo\AddressNormalizer::class);

    $detailFor = function (array $row) use ($normalizer): array {
        $sectorCode = $row['sector_code'] ?? null;
        $sectorLabelText = (string) ($row['sector_name'] ?? '—');
        $sectorLabelText .= filled($sectorCode) ? ' ('.$sectorCode.')' : '';

        return [
            'title' => (string) ($row['employee_name'] ?? '—'),
            'subtitle' => 'PIN '.($row['employee_id'] ?? '—').' · '.($row['captured_at'] ?? '—'),
            'status' => (string) ($row['source'] ?? '—'),
            'csv_name' => 'location-ping-'.$row['id'].'.csv',
            'fields' => [
                ['label' => 'Captured at', 'value' => (string) ($row['captured_at'] ?? '—')],
                ['label' => 'User', 'value' => ($row['employee_name'] ?? '—').' (PIN '.($row['employee_id'] ?? '—').')'],
                ['label' => 'Sector', 'value' => $sectorLabelText],
                ['label' => 'Coordinates', 'value' => (string) ($row['coords'] ?? '—')],
                ['label' => 'Accuracy', 'value' => filled($row['accuracy_m'] ?? null) ? $row['accuracy_m'].' m' : '—'],
                ['label' => 'Address', 'value' => $normalizer->clean($row['address'] ?? null) ?? '—'],
                ['label' => 'Source', 'value' => (string) ($row['source'] ?? '—')],
                ['label' => 'Device', 'value' => (string) ($row['device_id'] ?? '—')],
            ],
        ];
    };
@endphp

<div
    class="app-page zk-fade-in report-page"
    x-data="{
        detail: null,
        copied: false,
        openDetail(row) {
            this.detail = row;
            this.copied = false;
        },
        closeDetail() {
            this.detail = null;
            this.copied = false;
        },
        detailText() {
            if (! this.detail) return '';
            return this.detail.fields.map((field) => field.label + ': ' + field.value).join('\n');
        },
        copyDetail() {
            const text = this.detailText();
            const done = () => {
                this.copied = true;
                window.setTimeout(() => { this.copied = false; }, 1600);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done).catch(done);
            } else {
                done();
            }
        },
        downloadDetail() {
            if (! this.detail) return;
            const quote = String.fromCharCode(34);
            const cell = (value) => quote + String(value ?? '').split(quote).join(quote + quote) + quote;
            const lines = [
                this.detail.fields.map((field) => cell(field.label)).join(','),
                this.detail.fields.map((field) => cell(field.value)).join(',')
            ];
            const blob = new Blob([lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = this.detail.csv_name || 'row.csv';
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
        }
    }"
    x-init="window.zktecoGoogleMapsKey = {{ Js::from($googleMapsKey) }}; $nextTick(() => window.reportMaps?.initTrail?.({{ Js::from($mapPayload) }}, { elementId: 'locationHistoryMap' }))"
    wire:key="location-history-{{ md5(json_encode([$date_from,$date_to,$time_from,$time_to,$employee_id,$source,$sector_id,$department_id,$designation_id,$device_id,$max_accuracy_m,$q,$report['kpis']])) }}"
>
    <x-reports.print-header
        title="Location History"
        subtitle="Per-user location trail captured by Attandance_App"
        :filters-summary="$filtersSummary"
        :generated-at="$generatedAt"
    />

    <x-reports.page-heading
        eyebrow="Reports · Geo"
        title="Location History"
        description="Pick a user and a date range to replay their location trail. Time-of-day, source, accuracy, and address filters narrow the pings."
        accent="cyan"
    >
        <x-slot:actions>
            <x-ui.button variant="secondary" size="sm" icon="download" wire:click="exportCsv">Export CSV</x-ui.button>
            <x-ui.button variant="secondary" size="sm" icon="file-text" href="{{ $gridUrl }}" target="_blank" rel="noopener">Full grid</x-ui.button>
            <x-ui.button variant="ghost" size="sm" icon="printer" onclick="window.print()">Print</x-ui.button>
        </x-slot:actions>
    </x-reports.page-heading>

    {{-- Filters (collapsible) ---------------------------------------------- --}}
    <div class="print:hidden" x-data="{ filtersOpen: true }">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
                <span class="ui-section-title">
                    <x-ui.icon name="sliders" class="h-3.5 w-3.5" />
                    Report filters
                </span>
                @if ($activeFilterCount > 0)
                    <x-ui.badge variant="brand">{{ $activeFilterCount }} active</x-ui.badge>
                @endif
                <span class="text-xs text-[color:var(--ink-3)]">{{ $date_from }} → {{ $date_to }}</span>
            </div>

            <x-ui.button variant="secondary" size="xs" @click="filtersOpen = ! filtersOpen" x-bind:aria-expanded="filtersOpen">
                <x-ui.icon name="chevron-down" class="h-3.5 w-3.5 transition-transform duration-200" x-bind:class="filtersOpen ? 'rotate-180' : ''" />
                <span x-text="filtersOpen ? 'Hide filters' : 'Show filters'">Hide filters</span>
            </x-ui.button>
        </div>

        <div x-show="filtersOpen" x-transition.opacity.duration.150ms>
            <x-reports.filter-bar :grid-url="$gridUrl" reset-action="clearFilters">
                <x-slot:scope>
                    <x-reports.master-data-combobox
                        wire-key="location-history-sector"
                        col-class="xl:col-span-3"
                        :show-search-hint="false"
                        label="Sector"
                        placeholder="All sectors — search name"
                        search-wire-model="sector_search"
                        :search-value="$sector_search"
                        :options="$sectors"
                        :selected-id="$sector_id"
                        select-action="selectSector"
                        clear-action="clearSector"
                        all-label="All sectors"
                        empty-text="No sectors available."
                    />
                    <x-reports.master-data-combobox
                        wire-key="location-history-department"
                        col-class="xl:col-span-3"
                        :show-search-hint="false"
                        label="Department"
                        placeholder="All departments — search name"
                        search-wire-model="department_search"
                        :search-value="$department_search"
                        :options="$departments"
                        :selected-id="$department_id"
                        select-action="selectDepartment"
                        clear-action="clearDepartment"
                        all-label="All departments"
                        empty-text="No departments available."
                    />
                    <x-reports.master-data-combobox
                        wire-key="location-history-designation"
                        col-class="xl:col-span-3"
                        :show-search-hint="false"
                        label="Designation"
                        placeholder="All designations — search name"
                        search-wire-model="designation_search"
                        :search-value="$designation_search"
                        :options="$designations"
                        :selected-id="$designation_id"
                        select-action="selectDesignation"
                        clear-action="clearDesignation"
                        all-label="All designations"
                        empty-text="No designations for the selected department."
                    />
                    <x-reports.master-data-combobox
                        wire-key="location-history-device"
                        col-class="xl:col-span-3"
                        :show-search-hint="false"
                        label="Device"
                        placeholder="All devices — search id"
                        search-wire-model="device_search"
                        :search-value="$device_search"
                        :options="$devices"
                        :selected-id="$device_id"
                        select-action="selectDevice"
                        clear-action="clearDevice"
                        all-label="All devices"
                        empty-text="No devices for the current filters."
                    />
                </x-slot:scope>

                <x-slot:who>
                    <x-reports.employee-combobox
                        wire-key="location-history-employee"
                        col-class="md:col-span-2 xl:col-span-4"
                        :show-search-hint="false"
                    />
                    <label class="report-field xl:col-span-2">
                        <span>From</span>
                        <input type="date" wire:model.defer="date_from" class="ui-input">
                    </label>
                    <label class="report-field xl:col-span-2">
                        <span>To</span>
                        <input type="date" wire:model.defer="date_to" class="ui-input">
                    </label>
                    <label class="report-field xl:col-span-2">
                        <span>Time from</span>
                        <input type="time" wire:model.defer="time_from" class="ui-input">
                    </label>
                    <label class="report-field xl:col-span-2">
                        <span>Time to</span>
                        <input type="time" wire:model.defer="time_to" class="ui-input">
                    </label>
                </x-slot:who>

                <x-slot:refine>
                    <label class="report-field xl:col-span-3">
                        <span>Source</span>
                        <select wire:model.defer="source" class="ui-select">
                            <option value="all">All sources</option>
                            @foreach ($report['sources'] as $value)
                                <option value="{{ $value }}">{{ $value }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="report-field xl:col-span-3">
                        <span>Max accuracy (m)</span>
                        <input type="number" min="1" wire:model.defer="max_accuracy_m" class="ui-input" placeholder="e.g. 50">
                    </label>
                    <label class="report-field md:col-span-2 xl:col-span-6">
                        <span>Search address</span>
                        <input type="search" wire:model.defer="q" class="ui-input" placeholder="Area, street…">
                    </label>
                </x-slot:refine>

                <x-slot:activeFilters>
                    @if ($employee_id > 0)
                        <x-reports.filter-chip :label="$employee_label !== '' ? $employee_label : 'Employee #'.$employee_id" action="clearFilter('employee')" />
                    @endif
                    @if ($sector_id > 0)
                        <x-reports.filter-chip :label="'Sector: '.$sectorLabel($sector_id)" action="clearFilter('sector')" />
                    @endif
                    @if ($department_id > 0)
                        <x-reports.filter-chip :label="'Department: '.($departments->firstWhere('id', $department_id)?->name ?? $department_id)" action="clearFilter('department')" />
                    @endif
                    @if ($designation_id > 0)
                        <x-reports.filter-chip :label="'Designation: '.($designations->firstWhere('id', $designation_id)?->name ?? $designation_id)" action="clearFilter('designation')" />
                    @endif
                    @if ($device_id !== '')
                        <x-reports.filter-chip :label="'Device: '.$device_id" action="clearFilter('device')" />
                    @endif
                    @if ($time_from !== '' || $time_to !== '')
                        <x-reports.filter-chip :label="'Time: '.($time_from !== '' ? $time_from : '…').' – '.($time_to !== '' ? $time_to : '…')" action="clearFilter('time')" />
                    @endif
                    @if ($source !== 'all')
                        <x-reports.filter-chip :label="'Source: '.$source" action="clearFilter('source')" />
                    @endif
                    @if ($max_accuracy_m !== '')
                        <x-reports.filter-chip :label="'Accuracy ≤ '.$max_accuracy_m.' m'" action="clearFilter('accuracy')" />
                    @endif
                    @if ($q !== '')
                        <x-reports.filter-chip :label="'Address: '.$q" action="clearFilter('q')" />
                    @endif
                </x-slot:activeFilters>
            </x-reports.filter-bar>
        </div>
    </div>

    <div wire:loading.flex class="hidden items-center gap-2 text-sm text-[color:var(--ink-3)] print:hidden">
        <span class="report-spinner"></span> Refreshing report…
    </div>

    {{-- Map hero ----------------------------------------------------------- --}}
    <div class="ui-map-shell print:hidden">
        <x-ui.map-toolbar title="Trail map" :subtitle="$date_from.' → '.$date_to.' · '.count($mapPayload).' trail points'">
            <x-slot:actions>
                <x-ui.button variant="secondary" size="xs" icon="crosshairs" x-on:click="window.reportMaps?.fit('locationHistoryMap')">Fit</x-ui.button>
                <x-ui.button variant="ghost" size="xs" icon="maximize" x-on:click="window.reportMaps?.toggleFullscreen('locationHistoryMap')">Fullscreen</x-ui.button>
                <span class="hidden text-[11px] text-[color:var(--ink-3)] sm:inline">S = start, E = end, numbers = ping order</span>
            </x-slot:actions>
        </x-ui.map-toolbar>

        <div class="p-2 sm:p-3">
            <div id="locationHistoryMap" class="report-map report-map--full" wire:ignore></div>

            @if ($googleMapsKey === '')
                <x-ui.empty-state
                    class="mt-3"
                    icon="key"
                    title="Google Maps key is not configured"
                    description="Save the key in Settings → Mobile App API, or open /zkteco-ks.php after a GitHub apply."
                />
            @elseif (count($mapPayload) === 0)
                <x-ui.empty-state class="mt-3" icon="map" title="No map points" description="No usable coordinates in this filter set." />
            @endif
        </div>

        <div class="ui-map-legend">
            <span class="inline-flex items-center"><span class="ui-map-legend-dot bg-[color:var(--success)]"></span> Trail start</span>
            <span class="inline-flex items-center"><span class="ui-map-legend-dot bg-[color:var(--danger)]"></span> Trail end</span>
            <span class="inline-flex items-center"><span class="ui-map-legend-dot bg-[color:var(--brand)]"></span> Ping order</span>
            <span class="ml-auto">{{ count($mapPayload) }} {{ count($mapPayload) === 1 ? 'point' : 'points' }}</span>
        </div>

        @if ($trailGroups->isNotEmpty())
            <div class="flex flex-wrap items-center gap-1.5 border-t border-[color:var(--border)] px-3 py-2.5">
                <span class="ui-section-title mr-1">
                    <x-ui.icon name="users" class="h-3.5 w-3.5" />
                    Users
                </span>
                @foreach ($trailGroups as $group)
                    <button
                        type="button"
                        class="ui-chip"
                        wire:click="selectEmployee({{ $group['pin'] }}, @js($group['label'].' (PIN '.$group['pin'].')'))"
                        title="Filter this report by {{ $group['label'] }}"
                    >
                        {{ $group['label'] }}
                        <span class="tabular-nums text-[color:var(--ink-3)]">{{ $group['count'] }}</span>
                    </button>
                @endforeach
            </div>
        @endif
    </div>

    {{-- KPI strip ---------------------------------------------------------- --}}
    <div class="ui-kpi-grid">
        <x-ui.stat-card label="Location pings" :value="$report['kpis']['total']" :meta="$report['kpis']['total_matched'].' matched'" accent="cyan" icon="map" />
        <x-ui.stat-card label="Users" :value="$report['kpis']['employees']" meta="with pings in range" accent="brand" icon="users" />
        <x-ui.stat-card label="Avg accuracy" :value="$report['kpis']['avg_accuracy_m'] !== null ? $report['kpis']['avg_accuracy_m'].' m' : '—'" meta="lower is better" accent="emerald" icon="crosshairs" />
        <x-ui.stat-card
            label="Last seen"
            :value="$report['kpis']['last_seen'] ?? '—'"
            :meta="'first '.($report['kpis']['first_seen'] ?? '—')"
            accent="violet"
            icon="clock"
        />
    </div>

    {{-- Ping table --------------------------------------------------------- --}}
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="ui-section-title">
            <x-ui.icon name="clock" class="h-3.5 w-3.5" />
            Ping trail
        </h2>
        @if ($report['kpis']['total_matched'] > $report['kpis']['total'])
            <p class="text-xs text-[color:var(--ink-3)]">
                Showing {{ $report['kpis']['total'] }} of {{ $report['kpis']['total_matched'] }} —
                <a href="{{ $gridUrl }}" target="_blank" rel="noopener" class="font-semibold text-[color:var(--brand)] hover:underline">open full grid</a>
            </p>
        @else
            <p class="hidden text-xs text-[color:var(--ink-3)] print:hidden sm:block">Row menu opens a preview with copy, CSV, and print.</p>
        @endif
    </div>

    <x-ui.data-table
        :columns="9"
        :is-empty="$report['pings']->isEmpty()"
        :loading="true"
        empty-title="No location pings"
        empty-description="No captured locations match these filters."
        empty-icon="map-pin"
    >
        <x-slot:head>
            <tr>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Captured</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">User</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Sector</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Coordinates</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Accuracy</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Location</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Source</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Device</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)] text-right print:hidden">Actions</th>
            </tr>
        </x-slot:head>

        @foreach ($report['pings'] as $row)
            <tr wire:key="location-ping-row-{{ $row['id'] }}">
                <td class="whitespace-nowrap text-xs tabular-nums">{{ $row['captured_at'] }}</td>
                <td>
                    <div class="flex items-center gap-2">
                        <x-ui.avatar :name="$row['employee_name']" size="sm" />
                        <div class="min-w-0">
                            <p class="truncate font-medium text-[color:var(--ink)]">{{ $row['employee_name'] }}</p>
                            <p class="text-[11px] text-[color:var(--ink-3)]">PIN {{ $row['employee_id'] }}</p>
                        </div>
                    </div>
                </td>
                <td class="whitespace-nowrap text-xs">
                    {{ $row['sector_name'] }}@if (($row['sector_code'] ?? null) !== null)
                        <span class="font-mono text-[color:var(--ink-3)]">({{ $row['sector_code'] }})</span>
                    @endif
                </td>
                <td class="whitespace-nowrap font-mono text-[11px] tabular-nums text-[color:var(--ink-2)]">{{ $row['coords'] }}</td>
                <td class="whitespace-nowrap tabular-nums">{{ $row['accuracy_m'] !== null ? $row['accuracy_m'].' m' : '—' }}</td>
                <td class="max-w-[18rem]">
                    <x-ui.punch-location
                        :lat="$row['lat']"
                        :lng="$row['lng']"
                        :address="$row['address']"
                        :coords="$row['coords']"
                        :label="'Ping · '.$row['employee_name']"
                    />
                </td>
                <td>
                    <x-ui.badge :variant="$sourceChip($row['source'])">{{ $row['source'] }}</x-ui.badge>
                </td>
                <td class="whitespace-nowrap font-mono text-[11px] text-[color:var(--ink-2)]">{{ $row['device_id'] }}</td>
                <td class="text-right print:hidden">
                    @php $detail = $detailFor($row); @endphp
                    <x-ui.action-menu>
                        <x-ui.action-menu-item icon="eye" @click="openDetail({{ Js::from($detail) }})">View details</x-ui.action-menu-item>
                        <x-ui.action-menu-item icon="printer" @click="window.print()">Print report</x-ui.action-menu-item>
                    </x-ui.action-menu>
                </td>
            </tr>
        @endforeach

        <x-slot:footer>
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-[color:var(--border)] px-4 py-2.5 text-xs text-[color:var(--ink-3)]">
                <span>Showing {{ $report['pings']->count() }} of {{ $report['kpis']['total_matched'] }} pings</span>
                <span class="print:hidden">{{ $date_from }} → {{ $date_to }}</span>
            </div>
        </x-slot:footer>
    </x-ui.data-table>

    {{-- Row detail drawer (client-side) ------------------------------------- --}}
    <div
        x-show="detail"
        x-cloak
        x-transition.opacity.duration.150ms
        class="ui-drawer-overlay print:hidden"
        @click.self="closeDetail()"
        @keydown.escape.window="closeDetail()"
    >
        <div class="ui-drawer" role="dialog" aria-modal="true" aria-label="Location ping detail">
            <div class="ui-drawer-header">
                <div class="min-w-0">
                    <p class="ui-page-eyebrow">Ping detail</p>
                    <h2 class="text-base font-semibold text-[color:var(--ink)]" x-text="detail ? detail.title : ''"></h2>
                    <p class="mt-0.5 text-xs text-[color:var(--ink-3)]" x-text="detail ? detail.subtitle : ''"></p>
                </div>
                <button type="button" class="ui-icon-btn" @click="closeDetail()" aria-label="Close panel">
                    <x-ui.icon name="x" class="h-4 w-4" />
                </button>
            </div>

            <div class="ui-drawer-body">
                <template x-if="detail">
                    <dl class="grid grid-cols-1 gap-x-4 gap-y-3 sm:grid-cols-2">
                        <template x-for="field in detail.fields" :key="field.label">
                            <div class="min-w-0">
                                <dt class="text-[10px] font-bold uppercase tracking-[0.12em] text-[color:var(--ink-3)]" x-text="field.label"></dt>
                                <dd class="mt-0.5 break-words text-sm text-[color:var(--ink)]" x-text="field.value"></dd>
                            </div>
                        </template>
                    </dl>
                </template>
            </div>

            <div class="ui-drawer-footer">
                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.button variant="secondary" size="sm" icon="copy" @click="copyDetail()">
                        <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
                    </x-ui.button>
                    <x-ui.button variant="secondary" size="sm" icon="download" @click="downloadDetail()">CSV</x-ui.button>
                    <x-ui.button variant="ghost" size="sm" icon="printer" onclick="window.print()">Print</x-ui.button>
                </div>
            </div>
        </div>
    </div>

    <x-reports.print-signatures />
</div>
