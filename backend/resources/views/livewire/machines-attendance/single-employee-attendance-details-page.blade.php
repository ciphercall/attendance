@php
    $formatMinutes = static function (?int $totalMins): string {
        if ($totalMins === null) {
            return '—';
        }
        $m = max(0, (int) $totalMins);
        $h = intdiv($m, 60);
        $min = $m % 60;
        if ($h <= 0) {
            return "{$min}m";
        }

        return "{$h}h {$min}m";
    };

    $formatDateTime = static function (?string $iso): string {
        if (! $iso) {
            return '—';
        }

        return \Illuminate\Support\Carbon::parse($iso)->format('M j, H:i');
    };

    $formatJoiningDate = static function (?string $iso): string {
        if (! $iso) {
            return '—';
        }

        return \Illuminate\Support\Carbon::parse($iso)->format('M j, Y');
    };

    /**
     * Semantic day badge — same meaning as the old colour classes:
     * holiday = danger, late = warning, present = success, leave = info.
     */
    $dayBadge = static function (array $row): array {
        $type = strtolower(trim((string) ($row['attendanceType'] ?? '')));
        $late = (int) ($row['lateMinutes'] ?? 0) > 0 || (int) ($row['dynamicLateMinutes'] ?? 0) > 0;

        return match (true) {
            $type === 'holiday' => ['variant' => 'danger', 'label' => 'Holiday', 'late' => $late],
            $type === 'leave' => ['variant' => 'info', 'label' => 'Leave', 'late' => $late],
            $type === 'absent' => ['variant' => $late ? 'warning' : 'neutral', 'label' => 'Absent', 'late' => $late],
            $type === '' => ['variant' => 'neutral', 'label' => 'No record', 'late' => $late],
            default => ['variant' => $late ? 'warning' : 'success', 'label' => ucfirst($type), 'late' => $late],
        };
    };

    /**
     * Punch coordinates when the payload carries them; the ERP daily row only
     * sends times today, so the map anchor is rendered only when there is data.
     * App punches always render: a missing GPS capture is itself information.
     */
    $punchFor = static function (array $daily, string $prefix): array {
        $lat = $daily[$prefix.'Lat'] ?? $daily[$prefix.'_lat'] ?? null;
        $lng = $daily[$prefix.'Lng'] ?? $daily[$prefix.'_lng'] ?? null;
        $address = $daily[$prefix.'Address'] ?? $daily[$prefix.'_address'] ?? null;
        $coords = $daily[$prefix.'Coords'] ?? $daily[$prefix.'_coords'] ?? null;
        $deviceType = strtolower(trim((string) ($daily['device_type'] ?? '')));
        $isAppPunch = in_array($deviceType, ['android', 'mobile', 'ios', 'app'], true);

        return [
            'lat' => $lat,
            'lng' => $lng,
            'address' => $address,
            'coords' => $coords,
            'device_type' => $deviceType !== '' ? $deviceType : null,
            'has' => $isAppPunch || filled($address) || filled($coords) || (is_numeric($lat) && is_numeric($lng)),
        ];
    };

    $totalRows = (int) ($meta['total'] ?? 0);
    $metaPage = (int) ($meta['page'] ?? $page);
    $metaPerPage = (int) ($meta['per_page'] ?? $perPage);
    $metaLastPage = max(1, (int) ($meta['last_page'] ?? 1));
    $rangeFrom = $totalRows === 0 ? 0 : (($metaPage - 1) * $metaPerPage) + 1;
    $rangeTo = min($metaPage * $metaPerPage, $totalRows);

    $summaryTotals = ['present' => 0, 'late' => 0, 'absent' => 0, 'minutes' => 0];
    $shiftFallback = false;
    foreach ($employees as $employeeRow) {
        $summary = $employeeRow['summary'] ?? [];
        $summaryTotals['present'] += (int) ($summary['presentCount'] ?? 0);
        $summaryTotals['late'] += (int) ($summary['lateCount'] ?? 0);
        $summaryTotals['absent'] += (int) ($summary['absentCount'] ?? 0);
        $summaryTotals['minutes'] += (int) ($summary['totalWorkingMinutes'] ?? 0);
        $shiftFallback = $shiftFallback || (bool) ($summary['lateFromFallback'] ?? false);
    }

    $emptyTitle = $filterApplied ? 'No employees match this filter' : 'Filters not applied yet';
    $emptyDescription = $filterApplied
        ? 'Try another sector, employee or date range.'
        : 'Choose a date range and press Apply filter to load attendance.';
@endphp

<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Machines &amp; Attendance"
        title="Team Attendance Details"
        description="Summary for all employees you can access; expand a row for the daily breakdown. Use Apply filter to load the grid."
    />

    <x-ui.card title="Filters" icon="filter" subtitle="Sector and employee are optional — dates drive the grid.">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-4">
            <x-ui.field label="Sector (optional)">
                <x-ui.select wire:model.live="sectorId">
                    <option value="">All accessible sectors</option>
                    @foreach ($sectors as $sector)
                        <option value="{{ $sector['id'] }}">
                            {{ $sector['name'] }}@if (! empty($sector['sectorCode'])) ({{ $sector['sectorCode'] }})@endif
                        </option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>

            <x-ui.field label="Employee (optional)" hint="Pick a sector first to list its employees.">
                <x-ui.select wire:model="employeeId" :disabled="! $sectorId">
                    <option value="">All employees in scope</option>
                    @foreach ($employeeOptions as $employee)
                        <option value="{{ $employee['id'] }}">{{ $employee['name'] }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>

            <x-ui.field label="Start date">
                <x-ui.input type="date" wire:model="startDate" />
            </x-ui.field>

            <x-ui.field label="End date">
                <x-ui.input type="date" wire:model="endDate" />
            </x-ui.field>
        </div>

        <div class="mt-3 flex flex-wrap items-center gap-2">
            <span class="ui-section-title">Quick range</span>
            <x-ui.button variant="outline" size="xs" wire:click="applyDatePreset('today')">Today</x-ui.button>
            <x-ui.button variant="outline" size="xs" wire:click="applyDatePreset('last7')">Last 7 days</x-ui.button>
            <x-ui.button variant="outline" size="xs" wire:click="applyDatePreset('last30')">Last 30 days</x-ui.button>
            <x-ui.button variant="outline" size="xs" wire:click="applyDatePreset('this_month')">This month</x-ui.button>
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-2">
            <x-ui.icon name="clock" class="h-4 w-4 shrink-0 text-[color:var(--ink-3)]" />
            <p class="text-xs text-[color:var(--ink-3)]">
                Late is measured against each employee's own HRM shift (shift start + shift grace).
                @if ($shiftFallback)
                    <span class="font-semibold text-[color:var(--warning-ink)]">Shift window unavailable for some rows — 09:00 + 15 min assumed.</span>
                @endif
            </p>
        </div>

        <div class="mt-4 flex flex-wrap gap-2">
            <x-ui.button icon="search" wire:click="applyFilter" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="applyFilter,loadTeam,goToPage,updatedPerPage">Apply filter</span>
                <span wire:loading wire:target="applyFilter,loadTeam,goToPage,updatedPerPage">Loading…</span>
            </x-ui.button>
        </div>
    </x-ui.card>

    @if ($errorMessage !== '')
        <div class="ui-card">
            <div class="ui-card-body flex items-start gap-2">
                <x-ui.icon name="alert-triangle" class="mt-0.5 h-4 w-4 shrink-0 text-[color:var(--warning-ink)]" />
                <div class="min-w-0">
                    <p class="text-xs font-semibold text-[color:var(--ink)]">ERP session required</p>
                    <p class="text-xs text-[color:var(--ink-2)]">{{ $errorMessage }}</p>
                </div>
            </div>
        </div>
    @endif

    <div class="ui-kpi-grid">
        <x-ui.stat-card label="Present days" :value="$summaryTotals['present']" icon="user-check" accent="emerald" meta="Across the loaded page" />
        <x-ui.stat-card label="Late days" :value="$summaryTotals['late']" icon="clock" accent="amber" meta="After each employee's shift start + grace" />
        <x-ui.stat-card label="Absent days" :value="$summaryTotals['absent']" icon="x-circle" accent="rose" meta="No punch on a working day" />
        <x-ui.stat-card label="Work hours" :value="$formatMinutes($summaryTotals['minutes'])" icon="activity" accent="cyan" meta="Total working time" />
    </div>

    <x-ui.data-table
        :columns="6"
        :is-empty="count($employees) === 0"
        :loading="true"
        :empty-title="$emptyTitle"
        :empty-description="$emptyDescription"
        empty-icon="users"
    >
        <x-slot:head>
            <tr>
                <th class="w-8"></th>
                <th>Employee</th>
                <th>Working days</th>
                <th>Working time</th>
                <th>Late</th>
                <th>Attendance</th>
            </tr>
        </x-slot:head>

        @foreach ($employees as $row)
            @php
                $eid = (int) ($row['employeeId'] ?? 0);
                $summary = $row['summary'] ?? [];
                $isExpanded = isset($expanded[$eid]);
                $employeeName = $row['employeeName'] ?? '—';
            @endphp
            <tr wire:key="emp-{{ $eid }}">
                <td class="align-top">
                    <button
                        type="button"
                        class="ui-icon-btn"
                        wire:click="toggleExpand({{ $eid }})"
                        aria-label="{{ $isExpanded ? 'Collapse daily rows' : 'Expand daily rows' }}"
                        aria-expanded="{{ $isExpanded ? 'true' : 'false' }}"
                    >
                        <x-ui.icon :name="$isExpanded ? 'chevron-down' : 'chevron-right'" class="h-4 w-4" />
                    </button>
                </td>
                <td class="align-top">
                    <div class="flex items-center gap-2.5">
                        <x-ui.avatar :name="$employeeName" size="sm" />
                        <div class="min-w-0">
                            <p class="truncate text-[13px] font-semibold text-[color:var(--ink)]">{{ $employeeName }}</p>
                            <p class="truncate text-[11px] text-[color:var(--ink-3)]">{{ $row['designationName'] ?? '—' }}</p>
                            <p class="text-[11px] text-[color:var(--ink-3)]">Joined {{ $formatJoiningDate($row['joiningDate'] ?? null) }}</p>
                            <p class="truncate text-[11px] text-[color:var(--ink-3)]" title="Shift from HRM">
                                {{ $shiftWindows[$eid]['label'] ?? 'No shift on file' }}
                            </p>
                        </div>
                    </div>
                </td>
                <td class="align-top ui-mono">{{ $summary['totalWorkingDays'] ?? 0 }}</td>
                <td class="align-top ui-mono">{{ $formatMinutes($summary['totalWorkingMinutes'] ?? null) }}</td>
                <td class="align-top">
                    @if ((int) ($summary['lateCount'] ?? 0) > 0)
                        <x-ui.badge variant="warning" dot>{{ $summary['lateCount'] }}</x-ui.badge>
                    @else
                        <x-ui.badge variant="success" dot>On time</x-ui.badge>
                    @endif
                </td>
                <td class="align-top">
                    <div class="flex flex-wrap items-center gap-1">
                        <x-ui.badge variant="success">Present {{ $summary['presentCount'] ?? 0 }}</x-ui.badge>
                        <x-ui.badge variant="info">Leave {{ $summary['leaveCount'] ?? 0 }}</x-ui.badge>
                        <x-ui.badge variant="danger">Holiday {{ $summary['holidayCount'] ?? 0 }}</x-ui.badge>
                        <x-ui.badge variant="neutral">Absent {{ $summary['absentCount'] ?? 0 }}</x-ui.badge>
                    </div>
                </td>
            </tr>

            @if ($isExpanded)
                <tr wire:key="emp-detail-{{ $eid }}" class="ui-surface-2">
                    <td colspan="6" class="p-0">
                        <div class="ui-table-wrap p-3">
                            <table class="ui-table">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>In</th>
                                        <th>Out</th>
                                        <th>Work</th>
                                        <th>Type</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($row['dailyRows'] ?? [] as $daily)
                                        @php
                                            $badge = $dayBadge($daily);
                                            $inPunch = $punchFor($daily, 'in');
                                            $outPunch = $punchFor($daily, 'out');
                                        @endphp
                                        <tr
                                            wire:key="emp-{{ $eid }}-day-{{ $daily['date'] ?? $loop->index }}"
                                            @class([
                                                'ui-surface-2' => $badge['late'] || $badge['label'] === 'Holiday',
                                                'font-semibold' => $badge['late'] && $badge['label'] !== 'Holiday',
                                            ])
                                        >
                                            <td class="whitespace-nowrap">
                                                {{ ! empty($daily['date']) ? \Illuminate\Support\Carbon::parse($daily['date'])->format('D, M j') : '—' }}
                                            </td>
                                            <td class="whitespace-nowrap">
                                                <p class="ui-mono">{{ $formatDateTime($daily['inTime'] ?? null) }}</p>
                                                @php
                                                    $dailyLate = max((int) ($daily['lateMinutes'] ?? 0), (int) ($daily['dynamicLateMinutes'] ?? 0));
                                                    $lateTitle = 'Late by '.$dailyLate.' min against '.($shiftWindows[$eid]['label'] ?? 'the HRM shift')
                                                        .(($daily['lateFromFallback'] ?? false) ? ' (shift window unavailable — 09:00 + 15 min assumed)' : '');
                                                @endphp
                                                @if ($dailyLate > 0)
                                                    <x-ui.badge variant="warning" dot :title="$lateTitle">Late · {{ $dailyLate }} min</x-ui.badge>
                                                @endif
                                                @if ($inPunch['has'])
                                                    <x-ui.punch-location :lat="$inPunch['lat']" :lng="$inPunch['lng']" :address="$inPunch['address']" :coords="$inPunch['coords']" :device-type="$inPunch['device_type']" label="In punch" />
                                                @endif
                                            </td>
                                            <td class="whitespace-nowrap">
                                                <p class="ui-mono">{{ $formatDateTime($daily['outTime'] ?? null) }}</p>
                                                @if ($outPunch['has'])
                                                    <x-ui.punch-location :lat="$outPunch['lat']" :lng="$outPunch['lng']" :address="$outPunch['address']" :coords="$outPunch['coords']" :device-type="$outPunch['device_type']" label="Out punch" />
                                                @endif
                                            </td>
                                            <td class="whitespace-nowrap ui-mono">{{ $formatMinutes($daily['workMinutes'] ?? null) }}</td>
                                            <td>
                                                <div class="flex flex-wrap items-center gap-1">
                                                    <x-ui.badge :variant="$badge['variant']">{{ $badge['label'] }}</x-ui.badge>
                                                    @if ($badge['late'])
                                                        <x-ui.badge variant="warning" dot>Late</x-ui.badge>
                                                    @endif
                                                </div>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="5">
                                                <x-ui.empty-state icon="calendar" title="No daily rows" description="The ERP returned no days for this employee in the selected range." />
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </td>
                </tr>
            @endif
        @endforeach

        <x-slot:footer>
            <div class="flex flex-col gap-3 border-t border-[color:var(--border)] p-3 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-xs text-[color:var(--ink-3)]">
                    @if (! $filterApplied)
                        Filters not applied yet.
                    @elseif ($totalRows === 0)
                        No results for this filter.
                    @else
                        Showing {{ $rangeFrom }}–{{ $rangeTo }} of {{ $totalRows }} employees
                    @endif
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <label class="flex items-center gap-2 text-xs text-[color:var(--ink-3)]">
                        Per page
                        <x-ui.select wire:model.live="perPage" class="w-auto">
                            <option value="25">25</option>
                            <option value="50">50</option>
                            <option value="100">100</option>
                        </x-ui.select>
                    </label>
                    <x-ui.button
                        variant="outline"
                        size="sm"
                        icon="chevron-left"
                        wire:click="goToPage({{ max(1, $metaPage - 1) }})"
                        wire:loading.attr="disabled"
                        :disabled="$metaPage <= 1 || ! $filterApplied"
                    >
                        Previous
                    </x-ui.button>
                    <span class="text-xs text-[color:var(--ink-3)]">Page {{ $metaPage }} of {{ $metaLastPage }}</span>
                    <x-ui.button
                        variant="outline"
                        size="sm"
                        icon-right="chevron-right"
                        wire:click="goToPage({{ min($metaLastPage, $metaPage + 1) }})"
                        wire:loading.attr="disabled"
                        :disabled="$metaPage >= $metaLastPage || ! $filterApplied"
                    >
                        Next
                    </x-ui.button>
                </div>
            </div>
        </x-slot:footer>
    </x-ui.data-table>
</div>
