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
        $employee_id > 0 ? 'employee=#'.$employee_id : null,
        $sector_id > 0 ? 'sector='.$sectorLabel($sector_id) : null,
        $department_id > 0 ? 'department='.($departments->firstWhere('id', $department_id)?->name ?? '#'.$department_id) : null,
        $designation_id > 0 ? 'designation='.($designations->firstWhere('id', $designation_id)?->name ?? '#'.$designation_id) : null,
        $device_id !== '' ? 'device='.$device_id : null,
        $max_accuracy_m !== '' ? 'accuracy≤'.$max_accuracy_m.'m' : null,
    ])->filter()->implode(' · ');

    $sourceChip = fn (?string $value) => match (strtolower((string) $value)) {
        'foreground' => 'success',
        'background' => 'warning',
        'fcm_wake' => 'info',
        'manual' => 'neutral',
        default => 'neutral',
    };

    $activeFilterCount = collect([
        $employee_id > 0,
        $sector_id > 0,
        $department_id > 0,
        $designation_id > 0,
        $device_id !== '',
        $max_accuracy_m !== '',
    ])->filter()->count();
@endphp

<div
    class="app-page zk-fade-in report-page"
    x-data
    x-init="window.zktecoGoogleMapsKey = {{ Js::from($googleMapsKey) }}; $nextTick(() => window.reportMaps?.initGeo?.({{ Js::from($mapPayload) }}))"
    wire:key="geo-report-{{ md5(json_encode([$date_from,$date_to,$employee_id,$sector_id,$department_id,$designation_id,$device_id,$max_accuracy_m,$report['kpis']])) }}"
>
    <x-reports.print-header
        title="Geo Tracking Report"
        subtitle="Location trails from Attandance_App geo tracking"
        :filters-summary="$filtersSummary"
        :generated-at="$generatedAt"
    />

    <x-reports.page-heading
        title="Geo Tracking"
        description="Interactive map, live app presence, and per-employee trails from mobile location pings."
        accent="cyan"
    >
        <x-slot:actions>
            <x-ui.button variant="secondary" size="sm" icon="download" wire:click="exportCsv">Export CSV</x-ui.button>
            <x-ui.button variant="ghost" size="sm" icon="printer" onclick="window.print()">Print</x-ui.button>
        </x-slot:actions>
    </x-reports.page-heading>

    {{-- Live presence board (3 columns, polls every 30s) -------------------- --}}
    <livewire:reports.geo-presence-board />

    {{-- Filters ------------------------------------------------------------ --}}
    <div class="print:hidden">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
                <span class="ui-section-title">
                    <x-ui.icon name="sliders" class="h-3.5 w-3.5" />
                    Report filters
                </span>
                @if ($activeFilterCount > 0)
                    <x-ui.badge variant="brand">{{ $activeFilterCount }} active</x-ui.badge>
                @endif
            </div>
        </div>

        <x-reports.filter-bar reset-action="clearFilters">
            <x-slot:scope>
                <x-reports.master-data-combobox
                    wire-key="geo-sector"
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
                    wire-key="geo-department"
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
                    wire-key="geo-designation"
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
                    wire-key="geo-device"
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
                    wire-key="geo-employee"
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
                    <span>Max accuracy (m)</span>
                    <input type="number" min="0" step="1" wire:model.defer="max_accuracy_m" class="ui-input" placeholder="e.g. 100">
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
                @if ($max_accuracy_m !== '')
                    <x-reports.filter-chip :label="'Accuracy ≤ '.$max_accuracy_m.' m'" action="clearFilter('accuracy')" />
                @endif
            </x-slot:activeFilters>
        </x-reports.filter-bar>
    </div>

    <div wire:loading.flex class="hidden items-center gap-2 text-sm text-[color:var(--ink-3)] print:hidden">
        <span class="report-spinner"></span> Refreshing report…
    </div>

    {{-- KPI strip ---------------------------------------------------------- --}}
    <div class="ui-kpi-grid">
        <x-ui.stat-card label="Total pings" :value="$report['kpis']['total_pings']" meta="in selected range" accent="cyan" icon="map" />
        <x-ui.stat-card label="Employees" :value="$report['kpis']['unique_employees']" meta="with trail activity" accent="brand" icon="users" />
        <x-ui.stat-card label="Avg accuracy" :value="$report['kpis']['avg_accuracy_m'].' m'" meta="lower is better" accent="emerald" icon="crosshairs" />
    </div>

    {{-- Map hero ----------------------------------------------------------- --}}
    <div class="ui-map-shell print:hidden">
        <x-ui.map-toolbar title="Trail map" :subtitle="$date_from.' → '.$date_to.' · '.count($mapPayload).' mapped points'">
            <x-slot:actions>
                <x-ui.button variant="secondary" size="xs" icon="crosshairs" x-on:click="window.reportMaps?.fit('geoTrackingMap')">Fit</x-ui.button>
                <x-ui.button variant="ghost" size="xs" icon="maximize" x-on:click="window.reportMaps?.toggleFullscreen('geoTrackingMap')">Fullscreen</x-ui.button>
                <span class="hidden text-[11px] text-[color:var(--ink-3)] sm:inline">Hover a marker for the trail detail</span>
            </x-slot:actions>
        </x-ui.map-toolbar>

        <div class="p-2 sm:p-3">
            <div id="geoTrackingMap" class="report-map report-map--full" wire:ignore></div>

            @if ($googleMapsKey === '')
                <x-ui.empty-state
                    class="mt-3"
                    icon="key"
                    title="Google Maps key is not configured"
                    description="Save the key in Settings → Mobile App API, or open /zkteco-maps-key.php after a GitHub apply. GOOGLE_MAPS_API_KEY in .env also works (apply does not copy .env)."
                />
            @elseif (count($mapPayload) === 0)
                <x-ui.empty-state class="mt-3" icon="map" title="No map points" description="No map points in this range." />
            @endif
        </div>

        <div class="ui-map-legend">
            <span class="inline-flex items-center"><span class="ui-map-legend-dot bg-[color:var(--brand)]"></span> Employee ping</span>
            <span class="inline-flex items-center"><span class="ui-map-legend-dot bg-[color:var(--info)]"></span> Trail line</span>
            <span class="inline-flex items-center"><span class="ui-map-legend-dot bg-[color:var(--ink-3)]"></span> Junk addresses are hidden</span>
            <span class="ml-auto">{{ $report['kpis']['unique_employees'] }} {{ $report['kpis']['unique_employees'] === 1 ? 'employee' : 'employees' }}</span>
        </div>
    </div>

    {{-- Employee activity --------------------------------------------------- --}}
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="ui-section-title">
            <x-ui.icon name="users" class="h-3.5 w-3.5" />
            Employee activity
        </h2>
        <p class="hidden text-xs text-[color:var(--ink-3)] print:hidden sm:block">Click an employee to filter the map and the ping trail.</p>
    </div>

    <x-ui.data-table
        :columns="4"
        :is-empty="$report['employees']->isEmpty()"
        :loading="true"
        empty-title="No employee geo activity"
        empty-description="No employee geo activity."
        empty-icon="users"
    >
        <x-slot:head>
            <tr>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Employee</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Pings</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Last ping</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Span°</th>
            </tr>
        </x-slot:head>

        @foreach ($report['employees'] as $row)
            <tr wire:key="geo-employee-row-{{ $row['employee_id'] }}">
                <td>
                    <button
                        type="button"
                        class="flex items-center gap-2 text-left"
                        wire:click="selectEmployee({{ $row['employee_id'] }}, @js($row['employee_name'].' (PIN '.$row['employee_id'].')'))"
                        title="Filter every panel by {{ $row['employee_name'] }}"
                    >
                        <x-ui.avatar :name="$row['employee_name']" size="sm" />
                        <span class="min-w-0">
                            <span class="block truncate font-medium text-[color:var(--brand)]">{{ $row['employee_name'] }}</span>
                            <span class="block text-[11px] text-[color:var(--ink-3)]">PIN {{ $row['employee_id'] }}</span>
                        </span>
                    </button>
                </td>
                <td class="tabular-nums">{{ $row['ping_count'] }}</td>
                <td class="whitespace-nowrap text-xs tabular-nums">{{ $row['last_ping'] }}</td>
                <td class="tabular-nums">{{ $row['span_deg'] }}</td>
            </tr>
        @endforeach
    </x-ui.data-table>

    {{-- Ping trail --------------------------------------------------------- --}}
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="ui-section-title">
            <x-ui.icon name="bolt" class="h-3.5 w-3.5" />
            Ping trail
        </h2>
        <p class="hidden text-xs text-[color:var(--ink-3)] print:hidden sm:block">Newest {{ min(120, $report['pings']->count()) }} of {{ $report['pings']->count() }} pings</p>
    </div>

    <x-ui.data-table
        :columns="6"
        :is-empty="$report['pings']->isEmpty()"
        :loading="true"
        empty-title="No geo pings"
        empty-description="No geo pings in this range."
        empty-icon="map-pin"
    >
        <x-slot:head>
            <tr>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Captured</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Employee</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Lat / Lng</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Accuracy</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Location</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Source</th>
            </tr>
        </x-slot:head>

        @foreach ($report['pings']->take(120) as $ping)
            <tr wire:key="geo-ping-row-{{ $ping['id'] }}">
                <td class="whitespace-nowrap text-xs tabular-nums">{{ $ping['captured_at'] }}</td>
                <td>
                    <div class="min-w-0">
                        <p class="truncate font-medium text-[color:var(--ink)]">{{ $ping['employee_name'] }}</p>
                        <p class="text-[11px] text-[color:var(--ink-3)]">PIN {{ $ping['employee_id'] }}</p>
                    </div>
                </td>
                <td class="whitespace-nowrap font-mono text-[11px] tabular-nums text-[color:var(--ink-2)]">{{ number_format($ping['lat'], 5) }}, {{ number_format($ping['lng'], 5) }}</td>
                <td class="whitespace-nowrap tabular-nums">{{ $ping['accuracy_m'] !== null ? $ping['accuracy_m'].' m' : '—' }}</td>
                <td class="max-w-[18rem]">
                    <x-ui.punch-location
                        :lat="$ping['lat']"
                        :lng="$ping['lng']"
                        :address="$ping['address']"
                        :coords="$ping['coords'] ?? null"
                        :label="'Ping · '.$ping['employee_name']"
                    />
                </td>
                <td>
                    <x-ui.badge :variant="$sourceChip($ping['source'])">{{ $ping['source'] }}</x-ui.badge>
                </td>
            </tr>
        @endforeach

        <x-slot:footer>
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-[color:var(--border)] px-4 py-2.5 text-xs text-[color:var(--ink-3)]">
                <span>Showing {{ min(120, $report['pings']->count()) }} of {{ $report['pings']->count() }} pings</span>
                <span class="print:hidden">{{ $filtersSummary }}</span>
            </div>
        </x-slot:footer>
    </x-ui.data-table>

    <x-reports.print-signatures />
</div>
