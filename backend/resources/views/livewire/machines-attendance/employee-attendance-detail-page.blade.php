<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Machines &amp; Attendance"
        title="{{ $employeeRow->name ?: 'Employee #'.$employeeRow->erp_employee_id }}"
        description="Read-only attendance days for the last 30 days, read from the local mirror."
        :back="route('machines.single-employee-attendance-details')"
        back-label="Back to team attendance"
    >
        <x-slot:actions>
            <x-ui.badge :variant="$presentToday ? 'success' : 'danger'" dot>
                {{ $presentToday ? 'Present today' : 'No attendance today' }}
            </x-ui.badge>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="ui-card pcns-detail-card">
        <dl class="pcns-detail-grid">
            <div>
                <dt>Employee code</dt>
                <dd class="ui-mono">{{ $employeeRow->emp_id ?: '—' }}</dd>
            </div>
            <div>
                <dt>Employee ID</dt>
                <dd class="ui-mono">{{ $employeeRow->erp_employee_id }}</dd>
            </div>
            <div>
                <dt>Status</dt>
                <dd>
                    <x-ui.badge :variant="$employeeRow->isActive() ? 'success' : 'neutral'" dot>
                        {{ ucfirst((string) ($employeeRow->employment_status ?? 'approved')) }}
                    </x-ui.badge>
                </dd>
            </div>
            <div>
                <dt>Sector</dt>
                <dd>
                    @if ($sectorLabel)
                        <x-ui.badge variant="brand">{{ $sectorLabel }}</x-ui.badge>
                    @else
                        <span class="text-[color:var(--ink-3)]">—</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt>Designation</dt>
                <dd>{{ $employeeRow->designation_name ?: '—' }}</dd>
            </div>
            <div>
                <dt>Department</dt>
                <dd>{{ $employeeRow->department_name ?: '—' }}</dd>
            </div>
        </dl>
    </div>

    <x-ui.data-table
        :columns="5"
        :is-empty="$days->isEmpty()"
        empty-title="No attendance days on record"
        empty-description="Nothing has been recorded for this employee in the last 30 days."
        empty-icon="calendar-days"
    >
        <x-slot:head>
            <tr>
                <th>Date</th>
                <th>In</th>
                <th>Out</th>
                <th>Late</th>
                <th>Status</th>
            </tr>
        </x-slot:head>

        @foreach ($days as $day)
            <tr wire:key="employee-attendance-day-{{ $day->id }}">
                <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($day->request_date)->format('Y-m-d') }}</td>
                <td class="ui-mono">{{ $day->requested_in_time ? \Illuminate\Support\Carbon::parse($day->requested_in_time)->format('H:i') : '—' }}</td>
                <td class="ui-mono">{{ $day->requested_out_time ? \Illuminate\Support\Carbon::parse($day->requested_out_time)->format('H:i') : '—' }}</td>
                <td class="ui-mono">{{ (int) ($day->late_minutes ?? 0) > 0 ? (int) $day->late_minutes.'m' : '—' }}</td>
                <td>
                    <x-ui.badge
                        :variant="match (strtolower((string) $day->status)) { 'approved' => 'success', 'rejected' => 'danger', default => 'warning' }"
                        dot
                    >{{ ucfirst((string) $day->status) }}</x-ui.badge>
                    <span class="ml-1 text-[11px] text-[color:var(--ink-3)]">{{ $day->device_type }}</span>
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>
</div>
