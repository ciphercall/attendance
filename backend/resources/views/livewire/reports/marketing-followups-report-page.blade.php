@php
    $filtersSummary = collect([
        $date_from.' → '.$date_to,
        $q !== '' ? 'q='.$q : null,
        $party_id > 0 ? 'party=#'.$party_id : null,
        $status !== 'all' ? 'status='.$status : null,
        $priority !== 'all' ? 'priority='.$priority : null,
        $employee_id > 0 ? 'employee=#'.$employee_id : null,
    ])->filter()->implode(' · ');

    $statusChip = fn (string $value) => match (strtolower($value)) {
        'completed', 'closed', 'done' => 'success',
        'in_progress', 'draft', 'open' => 'warning',
        'cancelled' => 'danger',
        default => 'info',
    };

    $partyLabel = $party_id > 0
        ? (collect($report['parties'])->firstWhere('id', $party_id)['name'] ?? '#'.$party_id)
        : null;

    $tableRows = $report['rows']->take(120);

    $detailOf = function (array $row): array {
        return [
            'title' => $row['title'],
            'subtitle' => 'Follow-up · '.str_replace('_', ' ', $row['status']),
            'fields' => array_values(array_filter([
                ['label' => 'Due date', 'value' => $row['due_date']],
                ['label' => 'Party', 'value' => $row['party_name']],
                ['label' => 'Party type', 'value' => $row['party_type']],
                ['label' => 'Employee', 'value' => $row['employee_name']],
                ['label' => 'Assigned to', 'value' => $row['assigned_name']],
                ['label' => 'Priority', 'value' => str_replace('_', ' ', $row['priority'])],
                ['label' => 'Status', 'value' => str_replace('_', ' ', $row['status'])],
                ['label' => 'Completed at', 'value' => $row['completed_at']],
                ['label' => 'Description', 'value' => $row['description']],
                ['label' => 'Notes', 'value' => $row['notes']],
            ], fn (array $field) => filled($field['value']) && $field['value'] !== '—')),
            'maps' => null,
            'href' => null,
            'copy' => implode(' · ', array_values(array_filter([
                $row['title'],
                $row['due_date'],
                $row['party_name'],
                $row['employee_name'],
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
    wire:key="followups-{{ md5(json_encode([$date_from,$date_to,$party_id,$employee_id,$status,$priority,$q,$report['kpis']])) }}"
>
    <x-reports.print-header
        title="Follow-ups"
        subtitle="Follow-up actions captured by Attandance_App"
        :filters-summary="$filtersSummary"
        :generated-at="$generatedAt"
    />

    <x-reports.page-heading
        eyebrow="Reports · Marketing"
        title="Follow-ups"
        description="Follow-up actions captured by the marketing team, filtered by due date, party, owner and priority."
        accent="violet"
    />

    <x-reports.kpi-grid :items="[
        ['label' => 'Total', 'value' => $report['kpis']['total'], 'meta' => 'in selected range', 'accent' => 'brand', 'icon' => 'clipboard'],
        ['label' => 'Open', 'value' => $report['kpis']['open'], 'meta' => 'open / in progress', 'accent' => 'amber', 'icon' => 'clock'],
        ['label' => 'Completed', 'value' => $report['kpis']['completed'], 'meta' => 'done', 'accent' => 'emerald', 'icon' => 'check'],
        ['label' => 'Overdue', 'value' => $report['kpis']['overdue'], 'meta' => 'past due', 'accent' => 'rose', 'icon' => 'flag'],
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
            <x-reports.filter-bar reset-action="clearFilters" :grid-url="$gridUrl">
                <x-slot:scope>
                    <label class="report-field xl:col-span-4">
                        <span>Party</span>
                        <select wire:model.defer="party_id" class="ui-select">
                            <option value="0">All parties</option>
                            @foreach ($report['parties'] as $party)
                                <option value="{{ $party['id'] }}">{{ $party['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="report-field xl:col-span-4">
                        <span>Status</span>
                        <select wire:model.defer="status" class="ui-select">
                            <option value="all">All</option>
                            @foreach ($report['statuses'] as $value)
                                <option value="{{ $value }}">{{ str_replace('_', ' ', $value) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="report-field xl:col-span-4">
                        <span>Priority</span>
                        <select wire:model.defer="priority" class="ui-select">
                            <option value="all">All</option>
                            @foreach ($report['priorities'] as $value)
                                <option value="{{ $value }}">{{ str_replace('_', ' ', $value) }}</option>
                            @endforeach
                        </select>
                    </label>
                </x-slot:scope>

                <x-slot:who>
                    <x-reports.employee-combobox
                        wire-key="followups-employee"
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
                        <input type="search" wire:model.defer="q" class="ui-input" placeholder="Title, description, notes, party…">
                    </label>
                </x-slot:refine>

                <x-slot:activeFilters>
                    @if ($employee_id > 0)
                        <x-reports.filter-chip :label="$employee_label !== '' ? $employee_label : 'Employee #'.$employee_id" action="clearFilter('employee')" />
                    @endif
                    @if ($partyLabel !== null)
                        <x-reports.filter-chip :label="'Party: '.$partyLabel" action="clearFilter('party')" />
                    @endif
                    @if ($status !== 'all')
                        <x-reports.filter-chip :label="'Status: '.str_replace('_', ' ', $status)" action="clearFilter('status')" />
                    @endif
                    @if ($priority !== 'all')
                        <x-reports.filter-chip :label="'Priority: '.str_replace('_', ' ', $priority)" action="clearFilter('priority')" />
                    @endif
                    @if ($q !== '')
                        <x-reports.filter-chip :label="'Search: '.$q" action="clearFilter('q')" />
                    @endif
                </x-slot:activeFilters>
            </x-reports.filter-bar>
        </div>
    </div>

    <x-ui.data-table
        :columns="10"
        :is-empty="$tableRows->isEmpty()"
        :loading="true"
        empty-title="No follow-ups"
        empty-description="No follow-ups match these filters."
        empty-icon="flag"
    >
        <x-slot:head>
            <tr>
                <th>Due Date</th>
                <th>Title</th>
                <th>Party</th>
                <th>Type</th>
                <th>Employee</th>
                <th>Assigned To</th>
                <th>Priority</th>
                <th>Status</th>
                <th>Photos</th>
                <th class="text-right print:hidden">Actions</th>
            </tr>
        </x-slot:head>

        @foreach ($tableRows as $row)
            @php($rowDetail = $detailOf($row))
            <tr wire:key="followup-row-{{ $row['id'] }}">
                <td class="whitespace-nowrap text-xs">{{ $row['due_date'] }}</td>
                <td>
                    <div class="font-medium text-[color:var(--ink)]">{{ $row['title'] }}</div>
                    @if ($row['description'] !== '')
                        <div class="text-xs text-[color:var(--ink-3)]">{{ $row['description'] }}</div>
                    @endif
                    @if ($row['notes'] !== '')
                        <div class="text-xs text-[color:var(--ink-3)]">{{ $row['notes'] }}</div>
                    @endif
                </td>
                <td>{{ $row['party_name'] }}</td>
                <td class="whitespace-nowrap text-xs capitalize">{{ $row['party_type'] }}</td>
                <td>{{ $row['employee_name'] }}</td>
                <td>{{ $row['assigned_name'] }}</td>
                <td class="whitespace-nowrap text-xs capitalize">{{ $row['priority'] }}</td>
                <td><x-zkteco.status-chip :variant="$statusChip($row['status'])" :dot="false">{{ $row['status'] }}</x-zkteco.status-chip></td>
                <td><x-reports.photo-cell :photos="$row['photos']" :label="$row['party_name']" /></td>
                <td class="text-right print:hidden">
                    <x-ui.action-menu>
                        <x-ui.action-menu-item icon="eye" x-on:click="detail = {{ Js::from($rowDetail) }}">View details</x-ui.action-menu-item>
                        <x-ui.action-menu-item icon="printer" x-on:click="window.print()">Print</x-ui.action-menu-item>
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
                </div>
            </div>
        </div>
    </template>

    <x-reports.print-signatures />
</div>
