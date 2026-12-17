<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Machines &amp; Attendance"
        title="Attendance Requests"
        description="Supervisor and HR workflow with device-approval checks."
    >
        <x-slot:actions>
            <x-ui.button variant="secondary" size="sm" icon="refresh" wire:click="$refresh">Refresh</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
        <x-ui.stat-card label="Pending supervisor" :value="$totals['pending_supervisor']" icon="clock" accent="amber" meta="Awaiting team lead" />
        <x-ui.stat-card label="Pending HR" :value="$totals['pending_hr']" icon="user-check" accent="violet" meta="Supervisor approved" />
        <x-ui.stat-card label="Approved" :value="$totals['approved']" icon="badge-check" accent="emerald" meta="Workflow complete" />
        <x-ui.stat-card label="Rejected" :value="$totals['rejected']" icon="x-circle" accent="rose" meta="Declined requests" />
        <x-ui.stat-card label="Total" :value="$totals['total']" icon="list" accent="brand" meta="Matching current filters" />
    </div>

    <x-ui.card title="Filters" icon="filter">
        @if ($filterSectorStatus !== 'ok' || ($filterEmployeeStatus !== 'ok' && $filterEmployeeStatus !== 'no_results') || ($filterMetadataStatus !== 'ok' && $filterMetadataStatus !== 'no_results'))
            <div class="mb-4 flex flex-wrap gap-2">
                @if ($filterSectorStatus === 'disabled')
                    <x-ui.badge variant="warning" dot>ERP API not configured — sector list unavailable</x-ui.badge>
                @elseif ($filterSectorStatus === 'missing_session_token')
                    <x-ui.badge variant="warning" dot>ERP session not available — log out and sign in again</x-ui.badge>
                @elseif ($filterSectorStatus === 'fetch_failed')
                    <x-ui.badge variant="warning" dot>ERP sectors unavailable for your account</x-ui.badge>
                @endif
                @if ($filterEmployeeStatus === 'disabled')
                    <x-ui.badge variant="warning" dot>ERP API not configured — employee lookup unavailable</x-ui.badge>
                @elseif ($filterEmployeeStatus === 'missing_session_token')
                    <x-ui.badge variant="warning" dot>ERP session required for employee lookup</x-ui.badge>
                @elseif ($filterEmployeeStatus === 'fetch_failed')
                    <x-ui.badge variant="warning" dot>Employee lookup failed — check ERP connection and try again</x-ui.badge>
                @endif
                @if ($filterMetadataStatus === 'disabled')
                    <x-ui.badge variant="warning" dot>ERP API not configured — designation/department lookup unavailable</x-ui.badge>
                @elseif ($filterMetadataStatus === 'missing_session_token')
                    <x-ui.badge variant="warning" dot>ERP session required for designation/department lookup</x-ui.badge>
                @elseif ($filterMetadataStatus === 'fetch_failed')
                    <x-ui.badge variant="warning" dot>Designation/department lookup failed — check ERP connection and try again</x-ui.badge>
                @endif
            </div>
        @endif

        <div
            class="ui-filter-grid"
            x-data="{
                syncAllFilterDraft() {
                    document.querySelectorAll('[data-filter-combobox]').forEach((el) => {
                        const data = Alpine.$data(el);
                        if (data?.syncSearchToWire) {
                            data.syncSearchToWire();
                        }
                    });
                },
            }"
            @zk-sync-filter-draft.window="syncAllFilterDraft()"
        >
            <x-ui.field label="Employee ID">
                <x-ui.input wire:model.defer="filter_employee_id_input" placeholder="Exact employee ID" />
            </x-ui.field>

            @php
                $filteredSectors = $sectors->filter(function (array $sector) use ($filter_sector_search) {
                    $search = strtolower(trim($filter_sector_search));
                    if ($search === '') {
                        return true;
                    }

                    $haystack = strtolower(trim(((string) ($sector['name'] ?? '')).' '.((string) ($sector['sectorCode'] ?? ''))));

                    return $haystack !== '' && str_contains($haystack, $search);
                });
            @endphp

            <div data-filter-combobox wire:key="filter-sector-{{ $filter_sector_id }}">
                <x-zkteco.typable-combobox
                    label="Sector"
                    search-wire-model="filter_sector_search"
                    placeholder="Click to browse or type to narrow"
                    :show-clear="trim($filter_sector_search) !== '' || $filter_sector_id > 0"
                    clear-action="clearFilterSector"
                    :has-options="$filteredSectors->isNotEmpty()"
                    :client-side-search="true"
                    :initial-search="$filter_sector_search"
                >
                    @foreach ($filteredSectors as $sector)
                        @php
                            $sectorName = (string) ($sector['name'] ?? '');
                            $sectorCode = $sector['sectorCode'] ?? null;
                            $sectorLabel = $sectorCode !== null && $sectorCode !== ''
                                ? $sectorName.' ('.$sectorCode.')'
                                : $sectorName;
                        @endphp
                        <li x-show="matchesSearch(@js($sectorName.' '.($sectorCode ?? '')))">
                            <button
                                type="button"
                                wire:click="selectFilterSector({{ $sector['id'] }}, @js($sectorLabel))"
                                @click="open = false; search = @js($sectorLabel)"
                                class="ui-dropdown-item"
                            >
                                <span class="font-medium">{{ $sectorName }}</span>
                                @if ($sectorCode !== null && $sectorCode !== '')
                                    <span class="ui-mono text-[color:var(--ink-3)]">({{ $sectorCode }})</span>
                                @endif
                            </button>
                        </li>
                    @endforeach
                </x-zkteco.typable-combobox>
            </div>

            <div data-filter-combobox wire:key="filter-employee-{{ $filter_sector_id }}-{{ $filter_employee_id }}">
                <x-zkteco.typable-combobox
                    label="Employee name"
                    search-wire-model="filter_employee_search"
                    placeholder="Click to browse or type to narrow"
                    :show-clear="trim($filter_employee_search) !== '' || $filter_employee_id > 0"
                    clear-action="clearFilterEmployee"
                    open-action="ensureFilterEmployeeOptions"
                    :has-options="count($filterEmployeeOptions) > 0"
                    :client-side-search="true"
                    :initial-search="$filter_employee_search"
                >
                    @foreach ($filterEmployeeOptions as $employee)
                        @php
                            $label = $employee['name'].' ('.($employee['emp_code'] ?? 'emp-'.$employee['id']).')';
                            if (! empty($employee['designation'])) {
                                $label .= ' · '.$employee['designation'];
                            }
                            $searchBlob = strtolower(implode(' ', array_filter([
                                $employee['name'] ?? '',
                                $employee['emp_code'] ?? '',
                                (string) ($employee['id'] ?? ''),
                                $employee['designation'] ?? '',
                            ])));
                        @endphp
                        <li x-show="matchesSearch(@js($searchBlob))">
                            <button
                                type="button"
                                wire:click="selectFilterEmployee({{ $employee['id'] }}, @js($label), @js($employee['designation'] ?? ''), @js($employee['department'] ?? ''))"
                                @click="open = false; search = @js($label)"
                                class="ui-dropdown-item"
                            >
                                <span class="font-medium">{{ $employee['name'] }}</span>
                                <span class="ui-mono text-[color:var(--ink-3)]">{{ $employee['emp_code'] ?? 'PIN '.$employee['id'] }}</span>
                                @if (! empty($employee['designation']))
                                    <span class="block text-[11px] text-[color:var(--ink-3)]">{{ $employee['designation'] }}</span>
                                @endif
                            </button>
                        </li>
                    @endforeach
                </x-zkteco.typable-combobox>
            </div>

            <div data-filter-combobox wire:key="filter-designation-{{ $filter_sector_id }}">
                <x-zkteco.typable-combobox
                    label="Designation"
                    search-wire-model="filter_designation"
                    placeholder="Click to browse or type to narrow"
                    :show-clear="trim($filter_designation) !== ''"
                    clear-action="clearFilterDesignation"
                    open-action="ensureFilterMetadataOptions"
                    :has-options="count($filterDesignationOptions) > 0"
                    :client-side-search="true"
                    :initial-search="$filter_designation"
                >
                    @foreach ($filterDesignationOptions as $option)
                        <li x-show="matchesSearch(@js($option))">
                            <button
                                type="button"
                                wire:click="selectFilterDesignation(@js($option))"
                                @click="open = false; search = @js($option)"
                                class="ui-dropdown-item"
                            >
                                {{ $option }}
                            </button>
                        </li>
                    @endforeach
                </x-zkteco.typable-combobox>
            </div>

            <div data-filter-combobox wire:key="filter-department-{{ $filter_sector_id }}">
                <x-zkteco.typable-combobox
                    label="Department"
                    search-wire-model="filter_department"
                    placeholder="Click to browse or type to narrow"
                    :show-clear="trim($filter_department) !== ''"
                    clear-action="clearFilterDepartment"
                    open-action="ensureFilterMetadataOptions"
                    :has-options="count($filterDepartmentOptions) > 0"
                    :client-side-search="true"
                    :initial-search="$filter_department"
                >
                    @foreach ($filterDepartmentOptions as $option)
                        <li x-show="matchesSearch(@js($option))">
                            <button
                                type="button"
                                wire:click="selectFilterDepartment(@js($option))"
                                @click="open = false; search = @js($option)"
                                class="ui-dropdown-item"
                            >
                                {{ $option }}
                            </button>
                        </li>
                    @endforeach
                </x-zkteco.typable-combobox>
            </div>

            <x-zkteco.date-range-picker
                label="Date range"
                date-from-wire-model="filter_date_from"
                date-to-wire-model="filter_date_to"
                :date-from="$filter_date_from"
                :date-to="$filter_date_to"
            />

            <x-ui.field label="Status">
                <x-ui.select wire:model.defer="filter_status">
                    <option value="">All status</option>
                    <option value="pending">Pending</option>
                    <option value="approved">Approved</option>
                    <option value="rejected">Rejected</option>
                    <option value="supervisor_approved">Supervisor Approved</option>
                </x-ui.select>
            </x-ui.field>
        </div>

        <div class="mt-4 flex flex-wrap gap-2">
            {{-- The button sits outside the filter grid's x-data scope, so it
                 dispatches a window event the grid listens for. Calling
                 syncAllFilterDraft() directly threw "is not defined". --}}
            <x-ui.button variant="primary" size="sm" icon="filter" wire:click="applyFilters" x-on:click="$dispatch('zk-sync-filter-draft')">Apply filters</x-ui.button>
            <x-ui.button variant="secondary" size="sm" icon="rotate-ccw" wire:click="clearFilters">Clear filters</x-ui.button>
        </div>
    </x-ui.card>

    @if ($canSupervisorDecide || $canHrDecide)
        <div class="grid gap-3 md:grid-cols-2">
            @if ($canSupervisorDecide)
                <x-ui.card title="Supervisor remarks" icon="clipboard" subtitle="Attached to the next supervisor decision.">
                    <x-ui.input wire:model.defer="supervisorRemarks" placeholder="Optional remarks for supervisor actions" />
                </x-ui.card>
            @endif
            @if ($canHrDecide)
                <x-ui.card title="HR remarks" icon="clipboard" subtitle="Attached to the next HR decision.">
                    <x-ui.input wire:model.defer="hrRemarks" placeholder="Optional remarks for HR actions" />
                </x-ui.card>
            @endif
        </div>
    @endif

    <div wire:poll.visible.60s>
        <x-ui.data-table
            :columns="9"
            :is-empty="$rows->isEmpty()"
            empty-title="No attendance requests"
            empty-description="No request matches the current filters yet."
            empty-icon="inbox"
        >
            <x-slot:head>
                <tr>
                    <th>Employee</th>
                    <th>Employee ID</th>
                    <th>Sector / Department</th>
                    <th>Date</th>
                    <th>In punch</th>
                    <th>Out punch</th>
                    <th>Status</th>
                    <th>Remarks</th>
                    <th class="text-right">Actions</th>
                </tr>
            </x-slot:head>

            @foreach ($rows as $row)
                @php
                    $approval = $approvalMeta[$row->id] ?? ['eligible' => true, 'message' => ''];
                    $meta = $rowMeta[$row->id] ?? [];
                    $employeeName = $meta['employee_name'] ?? 'Employee #'.$row->employee_id;
                    $inLabel = $row->requested_in_time ? \Illuminate\Support\Carbon::parse($row->requested_in_time)->format('H:i') : '—';
                    $outLabel = $row->requested_out_time ? \Illuminate\Support\Carbon::parse($row->requested_out_time)->format('H:i') : 'no out yet';
                    $remarkText = trim(collect([$row->reason, $row->supervisor_remarks, $row->hr_remarks])
                        ->filter(fn ($value) => filled($value))
                        ->implode(' · '));
                    $statusVariant = match ($row->status) {
                        'approved' => 'success',
                        'rejected' => 'danger',
                        'pending' => 'warning',
                        default => 'info',
                    };
                @endphp
                <tr wire:key="attendance-request-row-{{ $row->id }}">
                    <td>
                        <div class="flex items-center gap-2.5">
                            <x-ui.avatar :name="$employeeName" size="sm" />
                            <div class="min-w-0">
                                <p class="truncate text-[13px] font-semibold text-[color:var(--ink)]">{{ $employeeName }}</p>
                                <p class="truncate text-[11px] text-[color:var(--ink-3)]">{{ $meta['designation'] ?? '—' }}</p>
                            </div>
                        </div>
                    </td>
                    <td class="ui-mono">{{ $row->employee_id }}</td>
                    <td>
                        <div class="flex flex-wrap items-center gap-1">
                            <x-ui.badge variant="brand">{{ $meta['sector_name'] ?? '—' }}</x-ui.badge>
                            @if (($meta['sector_code'] ?? null) !== null)
                                <x-ui.badge variant="neutral" class="ui-mono">{{ $meta['sector_code'] }}</x-ui.badge>
                            @endif
                            <x-ui.badge variant="neutral">{{ $meta['department'] ?? '—' }}</x-ui.badge>
                        </div>
                    </td>
                    <td class="whitespace-nowrap">{{ $meta['date_label'] ?? '—' }}</td>
                    <td class="min-w-[9rem]">
                        <p class="ui-mono text-[13px] font-semibold text-[color:var(--ink)]">{{ $inLabel }}</p>
                        @php
                            $rowLateMinutes = (int) ($row->late_minutes ?? 0);
                            $rowOutsideWindow = (bool) ($row->outside_window ?? false);
                            $lateTitle = 'Punched '.$rowLateMinutes.' min after the shift start + grace from HRM. Accepted for review — terminal punches are never rejected.';
                            $outsideTitle = 'Punch instant falls outside the HRM shift window. Accepted for review — terminal punches are never rejected.';
                        @endphp
                        @if ($rowLateMinutes > 0)
                            <x-ui.badge variant="warning" dot :title="$lateTitle">Late · {{ $rowLateMinutes }} min</x-ui.badge>
                        @endif
                        @if ($rowOutsideWindow && $rowLateMinutes === 0)
                            <x-ui.badge variant="danger" dot :title="$outsideTitle">Outside window</x-ui.badge>
                        @endif
                        <x-ui.punch-location :lat="$row->lat" :lng="$row->lng" :address="$row->address" :device-type="$row->device_type" label="In punch" />
                    </td>
                    <td class="min-w-[9rem]">
                        <p class="ui-mono text-[13px] font-semibold text-[color:var(--ink)]">{{ $outLabel }}</p>
                        <x-ui.punch-location :lat="$row->lat" :lng="$row->lng" :address="$row->address" :device-type="$row->device_type" label="Out punch" />
                    </td>
                    <td>
                        <x-ui.badge :variant="$statusVariant" dot>{{ str_replace('_', ' ', ucfirst((string) $row->status)) }}</x-ui.badge>
                        <p class="mt-1 text-[11px] text-[color:var(--ink-3)]">{{ $row->workflow_stage ?? 'Requested' }}</p>
                        @if (! $approval['eligible'])
                            <p class="mt-1 flex items-start gap-1 text-[11px] font-medium text-[color:var(--warning-ink)]">
                                <x-ui.icon name="alert-triangle" class="mt-0.5 h-3 w-3 shrink-0" />
                                <span>{{ $approval['message'] }}</span>
                            </p>
                        @endif
                        @if ($row->device_type || $row->device_identifier)
                            <p class="ui-mono mt-1 text-[10px] text-[color:var(--ink-3)]">
                                {{ $row->device_type ?: 'device' }}@if ($row->device_identifier) · {{ $row->device_identifier }}@endif
                            </p>
                        @endif
                    </td>
                    <td>
                        @if ($remarkText !== '')
                            <span class="ui-truncate block" title="{{ $remarkText }}">{{ $remarkText }}</span>
                        @else
                            <span class="text-[color:var(--ink-3)]">—</span>
                        @endif
                    </td>
                    <td class="text-right">
                        @if ($row->id < 0)
                            {{-- A row merged in from HRM: it has no local record, so
                                 Review and the approval actions cannot address it. --}}
                            <x-ui.badge variant="neutral" dot>Managed in HRM</x-ui.badge>
                        @else
                            <x-ui.action-menu>
                                <x-ui.action-menu-item icon="eye" wire-click="openDetail({{ $row->id }})">Review</x-ui.action-menu-item>
                                @if ($canSupervisorDecide)
                                    <div class="ui-dropdown-divider"></div>
                                    <x-ui.action-menu-item icon="check-circle" wire-click="decideSupervisor({{ $row->id }}, 'approved')">Supervisor approve</x-ui.action-menu-item>
                                    <x-ui.action-menu-item icon="x-circle" danger wire-click="decideSupervisor({{ $row->id }}, 'rejected')">Supervisor reject</x-ui.action-menu-item>
                                @endif
                                @if ($canHrDecide)
                                    <div class="ui-dropdown-divider"></div>
                                    <x-ui.action-menu-item icon="badge-check" wire-click="decideHr({{ $row->id }}, 'approved')">HR approve</x-ui.action-menu-item>
                                    <x-ui.action-menu-item icon="x-circle" danger wire-click="decideHr({{ $row->id }}, 'rejected')">HR reject</x-ui.action-menu-item>
                                @endif
                                <div class="ui-dropdown-divider"></div>
                                <x-ui.action-menu-item icon="printer" href="#" onclick="window.print(); return false;">Print</x-ui.action-menu-item>
                            </x-ui.action-menu>
                        @endif
                    </td>
                </tr>
            @endforeach

            <x-slot:footer>
                <x-zkteco.pager :paginator="$rows" />
            </x-slot:footer>
        </x-ui.data-table>
    </div>

    @if ($detail !== null)
        @php
            $detailName = $detailMeta['employee_name'] ?? 'Employee #'.$detail->employee_id;
            $detailStatusVariant = match ($detail->status) {
                'approved' => 'success',
                'rejected' => 'danger',
                'pending' => 'warning',
                default => 'info',
            };
            $detailIn = $detail->requested_in_time ? \Illuminate\Support\Carbon::parse($detail->requested_in_time)->format('M j, Y H:i') : '—';
            $detailOut = $detail->requested_out_time ? \Illuminate\Support\Carbon::parse($detail->requested_out_time)->format('M j, Y H:i') : 'No out time yet';
        @endphp

        <x-ui.drawer :title="$detailName" :subtitle="'Request #'.$detail->id.' · '.($detailMeta['date_label'] ?? '—')">
            <div class="flex flex-col gap-4">
                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.badge :variant="$detailStatusVariant" dot>{{ str_replace('_', ' ', ucfirst((string) $detail->status)) }}</x-ui.badge>
                    <x-ui.badge variant="neutral">{{ $detail->workflow_stage ?? 'Requested' }}</x-ui.badge>
                    @if ($detail->request_type)
                        <x-ui.badge variant="info">{{ str_replace('_', ' ', (string) $detail->request_type) }}</x-ui.badge>
                    @endif
                    @if ($detail->face_verified)
                        <x-ui.badge variant="success" dot>Face verified</x-ui.badge>
                    @else
                        <x-ui.badge variant="neutral">Face not verified</x-ui.badge>
                    @endif
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="ui-surface-2 rounded-xl border border-[color:var(--border)] p-3">
                        <p class="ui-section-title">Employee</p>
                        <p class="mt-1 text-sm font-semibold text-[color:var(--ink)]">{{ $detailName }}</p>
                        <p class="ui-mono text-[11px] text-[color:var(--ink-3)]">PIN {{ $detail->employee_id }}</p>
                        <p class="mt-1 text-xs text-[color:var(--ink-2)]">{{ $detailMeta['designation'] ?? '—' }}</p>
                        <p class="text-xs text-[color:var(--ink-3)]">{{ $detailMeta['department'] ?? '—' }}</p>
                    </div>
                    <div class="ui-surface-2 rounded-xl border border-[color:var(--border)] p-3">
                        <p class="ui-section-title">Sector &amp; device</p>
                        <p class="mt-1 text-sm font-semibold text-[color:var(--ink)]">{{ $detailMeta['sector_name'] ?? '—' }}</p>
                        <p class="ui-mono text-[11px] text-[color:var(--ink-3)]">{{ $detailMeta['sector_code'] ?? '—' }}</p>
                        <p class="mt-1 text-xs text-[color:var(--ink-2)]">{{ $detail->device_type ?: '—' }}</p>
                        <p class="ui-mono text-[11px] text-[color:var(--ink-3)]">{{ $detail->device_identifier ?: 'No device identifier' }}</p>
                    </div>
                </div>

                <div class="ui-surface-2 rounded-xl border border-[color:var(--border)] p-3">
                    <p class="ui-section-title">Request</p>
                    <dl class="mt-2 grid gap-2 sm:grid-cols-2">
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Date</dt>
                            <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $detailMeta['date_label'] ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Requested time</dt>
                            <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $detailIn }} — {{ $detailOut }}</dd>
                        </div>
                    </dl>
                </div>

                <div>
                    <p class="ui-section-title">Punch location</p>
                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                        <div class="rounded-xl border border-[color:var(--border)] p-3">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">In punch</p>
                            <x-ui.punch-location :lat="$detail->lat" :lng="$detail->lng" :address="$detail->address" :device-type="$detail->device_type" label="In punch" />
                        </div>
                        <div class="rounded-xl border border-[color:var(--border)] p-3">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Out punch</p>
                            <x-ui.punch-location :lat="$detail->lat" :lng="$detail->lng" :address="$detail->address" :device-type="$detail->device_type" label="Out punch" />
                        </div>
                    </div>
                </div>

                <div>
                    <p class="ui-section-title">Remarks</p>
                    <div class="mt-2 flex flex-col gap-2">
                        <div class="rounded-xl border border-[color:var(--border)] p-3">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Employee reason</p>
                            <p class="text-xs text-[color:var(--ink-2)]">{{ $detail->reason ?: '—' }}</p>
                        </div>
                        <div class="rounded-xl border border-[color:var(--border)] p-3">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Supervisor</p>
                            <p class="text-xs text-[color:var(--ink-2)]">{{ $detail->supervisor_remarks ?: '—' }}</p>
                        </div>
                        <div class="rounded-xl border border-[color:var(--border)] p-3">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">HR</p>
                            <p class="text-xs text-[color:var(--ink-2)]">{{ $detail->hr_remarks ?: '—' }}</p>
                        </div>
                    </div>
                </div>

                @if (! $detailApproval['eligible'])
                    <div class="flex items-start gap-2 rounded-xl border border-[color:var(--border)] p-3">
                        <x-ui.icon name="alert-triangle" class="mt-0.5 h-4 w-4 shrink-0 text-[color:var(--warning-ink)]" />
                        <p class="text-xs font-medium text-[color:var(--ink-2)]">{{ $detailApproval['message'] }}</p>
                    </div>
                @endif

                @if ($canSupervisorDecide)
                    <div class="rounded-xl border border-[color:var(--border)] p-3">
                        <x-ui.field label="Supervisor remarks" hint="Saved with the next supervisor decision.">
                            <x-ui.input wire:model.defer="supervisorRemarks" placeholder="Optional remarks for supervisor actions" />
                        </x-ui.field>
                    </div>
                @endif

                @if ($canHrDecide)
                    <div class="rounded-xl border border-[color:var(--border)] p-3">
                        <x-ui.field label="HR remarks" hint="Saved with the next HR decision.">
                            <x-ui.input wire:model.defer="hrRemarks" placeholder="Optional remarks for HR actions" />
                        </x-ui.field>
                    </div>
                @endif
            </div>

            <x-slot:footer>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <x-ui.button variant="ghost" size="sm" icon="x" wire:click="closeDrawer">Close</x-ui.button>
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($canSupervisorDecide)
                            <x-ui.button variant="success" size="sm" icon="check-circle" wire:click="decideSupervisor({{ $detail->id }}, 'approved')">Supervisor approve</x-ui.button>
                            <x-ui.button variant="danger" size="sm" icon="x-circle" wire:click="decideSupervisor({{ $detail->id }}, 'rejected')">Supervisor reject</x-ui.button>
                        @endif
                        @if ($canHrDecide)
                            <x-ui.button variant="primary" size="sm" icon="badge-check" wire:click="decideHr({{ $detail->id }}, 'approved')">HR approve</x-ui.button>
                            <x-ui.button variant="danger" size="sm" icon="x-circle" wire:click="decideHr({{ $detail->id }}, 'rejected')">HR reject</x-ui.button>
                        @endif
                    </div>
                </div>
            </x-slot:footer>
        </x-ui.drawer>
    @endif
</div>
