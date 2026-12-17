@php
    $selectedSector = $sector_id > 0 ? $sectors->firstWhere('id', $sector_id) : null;
    $selectedSectorLabel = $selectedSector === null
        ? '—'
        : (string) $selectedSector->name.(is_numeric($selectedSector->sector_code) && (int) $selectedSector->sector_code > 0 ? ' ('.(int) $selectedSector->sector_code.')' : '');

    $filtersSummary = collect([
        $date_from.' → '.$date_to,
        $status !== 'all' ? 'status='.$status : null,
        $device_type !== 'all' ? 'device='.$device_type : null,
        $sector_id > 0 ? 'sector='.$selectedSectorLabel : null,
        $employee_id > 0 ? 'employee=#'.$employee_id : null,
    ])->filter()->implode(' · ');

    $statusChip = fn (string $value) => match (strtolower($value)) {
        'approved' => 'success',
        'pending' => 'warning',
        'rejected' => 'danger',
        default => 'neutral',
    };
    $deviceChip = fn (string $value) => match (strtolower($value)) {
        'android' => 'info',
        'zkteco' => 'success',
        'hikvision' => 'info',
        'mixed' => 'warning',
        default => 'neutral',
    };

    $activeFilterCount = collect([
        $status !== 'all',
        $device_type !== 'all',
        $sector_id > 0,
        $employee_id > 0,
    ])->filter()->count();

    $normalizer = app(\App\Services\Geo\AddressNormalizer::class);

    // Everything the client-side drawer needs travels with the row, so opening
    // a preview never costs a Livewire round trip.
    $detailFor = function (array $row) use ($normalizer): array {
        $sectorCode = $row['sector_code'] ?? null;
        $sectorLabel = (string) ($row['sector_name'] ?? '—');
        $sectorLabel .= is_numeric($sectorCode) && (int) $sectorCode > 0 ? ' ('.(int) $sectorCode.')' : '';

        return [
            'title' => (string) ($row['employee_name'] ?? '—'),
            'subtitle' => 'PIN '.($row['employee_id'] ?? '—').' · '.($row['request_date'] ?? '—'),
            'status' => (string) ($row['status'] ?? '—'),
            'csv_name' => 'attendance-row-'.$row['id'].'.csv',
            'fields' => [
                ['label' => 'Date', 'value' => (string) ($row['request_date'] ?? '—')],
                ['label' => 'Employee', 'value' => ($row['employee_name'] ?? '—').' (PIN '.($row['employee_id'] ?? '—').')'],
                ['label' => 'Sector', 'value' => $sectorLabel],
                ['label' => 'In time', 'value' => filled($row['in_time'] ?? null) ? (string) $row['in_time'] : '—'],
                ['label' => 'Out time', 'value' => filled($row['out_time'] ?? null) ? (string) $row['out_time'] : '—'],
                ['label' => 'Status', 'value' => (string) ($row['status'] ?? '—')],
                ['label' => 'Device type', 'value' => (string) ($row['device_type'] ?? '—')],
                ['label' => 'Device', 'value' => (string) ($row['device_identifier'] ?? '—')],
                ['label' => 'Face verified', 'value' => ! empty($row['face_verified']) ? 'Yes' : 'No'],
                ['label' => 'Address', 'value' => $normalizer->clean($row['address'] ?? null) ?? '—'],
                ['label' => 'Coordinates', 'value' => $normalizer->formatCoords($row['lat'] ?? null, $row['lng'] ?? null) ?? '—'],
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
    x-init="$nextTick(() => window.reportCharts?.initAttendance?.({{ Js::from($chartPayload) }}))"
    wire:key="attendance-report-{{ md5(json_encode([$date_from,$date_to,$sector_id,$employee_id,$status,$device_type,$report['kpis']])) }}"
>
    <x-reports.print-header
        title="Attendance Report"
        subtitle="Organization punch report mirrored from Attandance_App history/report screens"
        :filters-summary="$filtersSummary"
        :generated-at="$generatedAt"
    />

    <x-reports.page-heading
        title="Attendance Report"
        description="Filter by range, sector, status, and device type — then print or export CSV."
        accent="brand"
    >
        <x-slot:actions>
            <x-ui.button variant="secondary" size="sm" icon="download" wire:click="exportCsv">Export CSV</x-ui.button>
            <x-ui.button variant="ghost" size="sm" icon="printer" onclick="window.print()">Print</x-ui.button>
        </x-slot:actions>
    </x-reports.page-heading>

    {{-- KPI strip ---------------------------------------------------------- --}}
    <div class="ui-kpi-grid">
        <x-ui.stat-card label="Total rows" :value="$report['kpis']['total']" meta="in selected range" accent="brand" icon="clipboard" />
        <x-ui.stat-card label="With punch in" :value="$report['kpis']['with_punch']" meta="has in-time" accent="emerald" icon="check-circle" />
        <x-ui.stat-card label="Approved" :value="$report['kpis']['approved']" meta="workflow" accent="cyan" icon="check" />
        <x-ui.stat-card label="Pending" :value="$report['kpis']['pending']" meta="awaiting decision" accent="amber" icon="clock" />
        <x-ui.stat-card label="Rejected" :value="$report['kpis']['rejected']" meta="declined" accent="rose" icon="x-circle" />
        <x-ui.stat-card label="ZKTeco rows" :value="$report['kpis']['zkteco']" meta="machine punches" accent="emerald" icon="cpu" />
        <x-ui.stat-card label="Hikvision rows" :value="$report['kpis']['hikvision']" meta="machine punches" accent="cyan" icon="scan-face" />
        <x-ui.stat-card label="Face verified" :value="$report['kpis']['face_verified_pct'].'%'" meta="of rows" accent="violet" icon="scan-face">
            <x-slot:footer>
                <x-ui.progress :value="$report['kpis']['face_verified_pct']" />
            </x-slot:footer>
        </x-ui.stat-card>
    </div>

    {{-- Charts ------------------------------------------------------------- --}}
    <div class="grid gap-4 xl:grid-cols-3">
        <div class="xl:col-span-2">
            <x-reports.chart-panel chart-id="attendanceDailyChart" title="Daily punch volume" />
        </div>
        <x-reports.chart-panel chart-id="attendanceDeviceChart" title="Device mix" height-class="h-64" />
    </div>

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
            <x-reports.filter-bar>
                <label class="report-field">
                    <span>From</span>
                    <input type="date" wire:model.defer="date_from" class="ui-input">
                </label>
                <label class="report-field">
                    <span>To</span>
                    <input type="date" wire:model.defer="date_to" class="ui-input">
                </label>
                <label class="report-field">
                    <span>Sector</span>
                    <select wire:model.defer="sector_id" class="ui-input">
                        <option value="0">All sectors</option>
                        @foreach ($sectors as $sector)
                            <option value="{{ $sector->id }}">
                                {{ $sector->name }}@if (is_numeric($sector->sector_code) && (int) $sector->sector_code > 0) ({{ (int) $sector->sector_code }})@endif
                            </option>
                        @endforeach
                    </select>
                </label>
                <x-reports.employee-combobox wire-key="attendance-employee" />
                <label class="report-field">
                    <span>Status</span>
                    <select wire:model.defer="status" class="ui-input">
                        <option value="all">All</option>
                        <option value="pending">Pending</option>
                        <option value="approved">Approved</option>
                        <option value="rejected">Rejected</option>
                    </select>
                </label>
                <label class="report-field">
                    <span>Device type</span>
                    <select wire:model.defer="device_type" class="ui-input">
                        <option value="all">All</option>
                        <option value="android">Android</option>
                        <option value="zkteco">ZKTeco</option>
                        <option value="hikvision">Hikvision</option>
                        <option value="mixed">Mixed</option>
                    </select>
                </label>
            </x-reports.filter-bar>
        </div>
    </div>

    <div wire:loading.flex class="hidden items-center gap-2 text-sm text-[color:var(--ink-3)] print:hidden">
        <span class="report-spinner"></span> Refreshing report…
    </div>

    {{-- Punch timeline ------------------------------------------------------ --}}
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="ui-section-title">
            <x-ui.icon name="calendar" class="h-3.5 w-3.5" />
            Punch timeline
        </h2>
        <p class="hidden text-xs text-[color:var(--ink-3)] print:hidden sm:block">
            Open the row menu for a quick preview with copy, CSV, and print.
        </p>
    </div>

    <x-ui.data-table
        :columns="10"
        :is-empty="$report['rows']->isEmpty()"
        :loading="true"
        empty-title="No attendance rows"
        empty-description="No attendance rows in this range."
        empty-icon="calendar"
    >
        <x-slot:head>
            <tr>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Date</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Employee</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Sector</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Sector code</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">In / Out</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Status</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Device</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Face</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)]">Location</th>
                <th class="sticky top-0 z-10 bg-[color:var(--surface-2)] text-right print:hidden">Actions</th>
            </tr>
        </x-slot:head>

        @foreach ($report['rows'] as $row)
            <tr wire:key="attendance-row-{{ $row['id'] }}">
                <td class="whitespace-nowrap tabular-nums">{{ $row['request_date'] ?? '—' }}</td>
                <td>
                    <div class="flex items-center gap-2">
                        <x-ui.avatar :name="$row['employee_name']" size="sm" />
                        <div class="min-w-0">
                            <p class="truncate font-medium text-[color:var(--ink)]">{{ $row['employee_name'] }}</p>
                            <p class="text-[11px] text-[color:var(--ink-3)]">PIN {{ $row['employee_id'] }}</p>
                        </div>
                    </div>
                </td>
                <td class="whitespace-nowrap">{{ $row['sector_name'] ?? '—' }}</td>
                <td class="font-mono text-xs tabular-nums">{{ $row['sector_code'] ?? '—' }}</td>
                <td class="whitespace-nowrap tabular-nums">{{ collect([$row['in_time'], $row['out_time']])->filter()->join(' / ') ?: '—' }}</td>
                <td>
                    <x-ui.badge :variant="$statusChip($row['status'])">{{ $row['status'] }}</x-ui.badge>
                </td>
                <td>
                    <div class="flex flex-col gap-1">
                        <x-ui.badge :variant="$deviceChip($row['device_type'])">{{ $row['device_type'] }}</x-ui.badge>
                        <span class="max-w-[12rem] truncate text-[11px] text-[color:var(--ink-3)]" title="{{ $row['device_identifier'] }}">{{ $row['device_identifier'] }}</span>
                    </div>
                </td>
                <td>
                    @if ($row['face_verified'])
                        <x-ui.badge variant="success" dot>Yes</x-ui.badge>
                    @else
                        <span class="text-[color:var(--ink-3)]">—</span>
                    @endif
                </td>
                <td class="max-w-[18rem]">
                    <x-ui.punch-location
                        :lat="$row['lat']"
                        :lng="$row['lng']"
                        :address="$row['address']"
                        :coords="$row['coords'] ?? null"
                        :label="'Punch location · '.$row['employee_name']"
                    />
                </td>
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
                <span>Showing {{ $report['rows']->count() }} of up to 500 rows</span>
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
        <div class="ui-drawer" role="dialog" aria-modal="true" aria-label="Attendance row detail">
            <div class="ui-drawer-header">
                <div class="min-w-0">
                    <p class="ui-page-eyebrow">Punch detail</p>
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
