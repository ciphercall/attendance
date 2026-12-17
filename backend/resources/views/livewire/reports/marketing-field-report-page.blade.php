@php
    $filtersSummary = collect([
        $date_from.' → '.$date_to,
        $market_id > 0 ? 'market=#'.$market_id : null,
        $party_type !== 'all' ? 'party='.$party_type : null,
        $employee_id > 0 ? 'employee=#'.$employee_id : null,
    ])->filter()->implode(' · ');

    $outcomeChip = fn (string $value) => match (strtolower($value)) {
        'won', 'completed', 'closed', 'success' => 'success',
        'open', 'pending', 'follow-up', 'follow_up' => 'warning',
        'lost', 'cancelled' => 'danger',
        default => 'info',
    };
    $priorityChip = fn (string $value) => match (strtolower($value)) {
        'high', 'urgent' => 'danger',
        'medium' => 'warning',
        'low' => 'info',
        default => 'neutral',
    };

    $visitRows = $report['visits']->take(80);
    $followupRows = $report['followups'];

    $visitDetailOf = function (array $visit): array {
        return [
            'title' => $visit['party_name'],
            'subtitle' => 'Marketing visit · '.str_replace('_', ' ', (string) $visit['status']),
            'fields' => array_values(array_filter([
                ['label' => 'Date', 'value' => $visit['visit_date']],
                ['label' => 'Visit no', 'value' => $visit['visit_no'] ?: '#'.$visit['id']],
                ['label' => 'Party type', 'value' => $visit['party_type']],
                ['label' => 'Market', 'value' => $visit['market_name']],
                ['label' => 'Agent', 'value' => $visit['employee_name'] !== '—' ? $visit['employee_name'].' (#'.$visit['employee_id'].')' : null],
                ['label' => 'Check in', 'value' => $visit['check_in_at']],
                ['label' => 'Check out', 'value' => $visit['check_out_at']],
                ['label' => 'Outcome', 'value' => $visit['outcome']],
                ['label' => 'Status', 'value' => $visit['status']],
            ], fn (array $field) => filled($field['value']) && $field['value'] !== '—')),
            'maps' => null,
            'href' => null,
            'copy' => implode(' · ', array_values(array_filter([
                $visit['visit_no'] ?: '#'.$visit['id'],
                $visit['visit_date'],
                $visit['party_name'],
                $visit['employee_name'],
            ], fn ($value) => filled($value) && $value !== '—'))),
        ];
    };

    $followupDetailOf = function (array $followup): array {
        return [
            'title' => $followup['title'],
            'subtitle' => 'Open follow-up · '.str_replace('_', ' ', (string) $followup['status']),
            'fields' => array_values(array_filter([
                ['label' => 'Due date', 'value' => $followup['due_date']],
                ['label' => 'Party', 'value' => $followup['party_name']],
                ['label' => 'Priority', 'value' => str_replace('_', ' ', (string) $followup['priority'])],
                ['label' => 'Status', 'value' => str_replace('_', ' ', (string) $followup['status'])],
            ], fn (array $field) => filled($field['value']) && $field['value'] !== '—')),
            'maps' => null,
            'href' => null,
            'copy' => implode(' · ', array_values(array_filter([
                $followup['title'],
                $followup['party_name'],
                $followup['due_date'],
                $followup['priority'],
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
    x-init="$nextTick(() => window.reportCharts?.initMarketing?.({{ Js::from($chartPayload) }}))"
    wire:key="marketing-report-{{ md5(json_encode([$date_from,$date_to,$market_id,$party_type,$employee_id,$report['kpis']])) }}"
>
    <x-reports.print-header
        title="Marketing Field Report"
        subtitle="Farm & Dealer visits, surveys, and follow-ups from Attandance_App"
        :filters-summary="$filtersSummary"
        :generated-at="$generatedAt"
    />

    <x-reports.page-heading
        title="Marketing Field"
        description="Operational visibility for markets, dealers, farms, visits, and open follow-ups."
        accent="violet"
    />

    <x-reports.kpi-grid :items="[
        ['label' => 'Visits', 'value' => $report['kpis']['visits'], 'meta' => 'in range', 'accent' => 'violet', 'icon' => 'sparkles'],
        ['label' => 'Check-ins', 'value' => $report['kpis']['check_ins'], 'meta' => 'started', 'accent' => 'brand', 'icon' => 'check-circle'],
        ['label' => 'Check-outs', 'value' => $report['kpis']['check_outs'], 'meta' => 'completed', 'accent' => 'emerald', 'icon' => 'logout'],
        ['label' => 'Surveys', 'value' => $report['kpis']['surveys'], 'meta' => 'farm surveys', 'accent' => 'cyan', 'icon' => 'clipboard'],
        ['label' => 'Open follow-ups', 'value' => $report['kpis']['open_followups'], 'meta' => 'needs action', 'accent' => 'amber', 'icon' => 'flag'],
        ['label' => 'Attachments', 'value' => $report['kpis']['attachments'], 'meta' => 'uploaded files', 'accent' => 'rose', 'icon' => 'file-text'],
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
            <x-reports.filter-bar :grid-url="$gridUrl">
                <x-slot:scope>
                    <label class="report-field xl:col-span-6">
                        <span>Market</span>
                        <select wire:model.defer="market_id" class="ui-select">
                            <option value="0">All markets</option>
                            @foreach ($report['markets'] as $market)
                                <option value="{{ $market['id'] }}">{{ $market['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="report-field xl:col-span-6">
                        <span>Party type</span>
                        <select wire:model.defer="party_type" class="ui-select">
                            <option value="all">All</option>
                            <option value="dealer">Dealer</option>
                            <option value="farm">Farm</option>
                            <option value="farmer">Farmer</option>
                            <option value="outlet">Outlet</option>
                            <option value="prospect">Prospect</option>
                        </select>
                    </label>
                </x-slot:scope>

                <x-slot:who>
                    <x-reports.employee-combobox
                        wire-key="marketing-employee"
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
            </x-reports.filter-bar>
        </div>
    </div>

    <div class="grid gap-4 xl:grid-cols-3">
        <div class="xl:col-span-2">
            <x-reports.chart-panel chart-id="marketingVisitsChart" title="Visits over time" />
        </div>
        <x-reports.chart-panel chart-id="marketingOutcomesChart" title="Visit outcomes" />
    </div>

    <x-ui.card title="Recent visits" icon="sparkles" body-class="p-0">
        <x-slot:actions>
            @if ($report['total_matched'] > 120)
                <a href="{{ $gridUrl }}" target="_blank" rel="noopener" class="ui-btn-ghost ui-btn-sm">
                    <x-ui.icon name="external-link" class="h-3.5 w-3.5" />
                    Open full grid
                </a>
            @endif
        </x-slot:actions>

        <x-ui.data-table
            :columns="7"
            :is-empty="$visitRows->isEmpty()"
            :loading="true"
            empty-title="No marketing visits"
            empty-description="No marketing visits in this range."
            empty-icon="sparkles"
            class="rounded-none border-0 shadow-none"
        >
            <x-slot:head>
                <tr>
                    <th>Date</th>
                    <th>Visit</th>
                    <th>Party</th>
                    <th>Market</th>
                    <th>Agent</th>
                    <th>Outcome</th>
                    <th class="text-right print:hidden">Actions</th>
                </tr>
            </x-slot:head>

            @foreach ($visitRows as $visit)
                @php($visitDetail = $visitDetailOf($visit))
                <tr wire:key="marketing-visit-row-{{ $visit['id'] }}">
                    <td class="whitespace-nowrap text-xs">{{ $visit['visit_date'] }}</td>
                    <td class="whitespace-nowrap text-xs">{{ $visit['visit_no'] ?: '#'.$visit['id'] }}</td>
                    <td>
                        <div class="font-medium text-[color:var(--ink)]">{{ $visit['party_name'] }}</div>
                        <div class="text-xs text-[color:var(--ink-3)]">{{ $visit['party_type'] }}</div>
                    </td>
                    <td>{{ $visit['market_name'] }}</td>
                    <td>{{ $visit['employee_name'] }}</td>
                    <td><x-zkteco.status-chip :variant="$outcomeChip((string) $visit['outcome'])">{{ $visit['outcome'] }}</x-zkteco.status-chip></td>
                    <td class="text-right print:hidden">
                        <x-ui.action-menu>
                            <x-ui.action-menu-item icon="eye" x-on:click="detail = {{ Js::from($visitDetail) }}">View details</x-ui.action-menu-item>
                            <x-ui.action-menu-item icon="printer" x-on:click="window.print()">Print</x-ui.action-menu-item>
                            <x-ui.action-menu-item icon="copy" x-on:click="copyRow({{ Js::from($visitDetail['copy']) }})">Copy</x-ui.action-menu-item>
                        </x-ui.action-menu>
                    </td>
                </tr>
            @endforeach

            <x-slot:footer>
                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-[color:var(--border)] px-4 py-2.5 text-[11px] text-[color:var(--ink-3)] print:hidden">
                    <span>Showing first {{ $visitRows->count() }} of {{ $report['total_matched'] }}</span>
                    @if ($report['total_matched'] > 120)
                        <a href="{{ $gridUrl }}" target="_blank" rel="noopener" class="font-semibold text-[color:var(--brand)] hover:underline">open full grid</a>
                    @endif
                </div>
            </x-slot:footer>
        </x-ui.data-table>
    </x-ui.card>

    <x-ui.card title="Open follow-ups" icon="flag" body-class="p-0">
        <x-ui.data-table
            :columns="6"
            :is-empty="$followupRows->isEmpty()"
            :loading="true"
            empty-title="No open follow-ups"
            empty-description="No open follow-ups."
            empty-icon="flag"
            class="rounded-none border-0 shadow-none"
        >
            <x-slot:head>
                <tr>
                    <th>Title</th>
                    <th>Party</th>
                    <th>Due</th>
                    <th>Priority</th>
                    <th>Status</th>
                    <th class="text-right print:hidden">Actions</th>
                </tr>
            </x-slot:head>

            @foreach ($followupRows as $followup)
                @php($followupDetail = $followupDetailOf($followup))
                <tr wire:key="marketing-followup-row-{{ $followup['id'] }}">
                    <td class="font-medium text-[color:var(--ink)]">{{ $followup['title'] }}</td>
                    <td>{{ $followup['party_name'] }}</td>
                    <td class="whitespace-nowrap text-xs">{{ $followup['due_date'] }}</td>
                    <td><x-zkteco.status-chip :variant="$priorityChip((string) $followup['priority'])" :dot="false">{{ $followup['priority'] }}</x-zkteco.status-chip></td>
                    <td><x-zkteco.status-chip :variant="$outcomeChip((string) $followup['status'])">{{ $followup['status'] }}</x-zkteco.status-chip></td>
                    <td class="text-right print:hidden">
                        <x-ui.action-menu>
                            <x-ui.action-menu-item icon="eye" x-on:click="detail = {{ Js::from($followupDetail) }}">View details</x-ui.action-menu-item>
                            <x-ui.action-menu-item icon="printer" x-on:click="window.print()">Print</x-ui.action-menu-item>
                            <x-ui.action-menu-item icon="copy" x-on:click="copyRow({{ Js::from($followupDetail['copy']) }})">Copy</x-ui.action-menu-item>
                        </x-ui.action-menu>
                    </td>
                </tr>
            @endforeach
        </x-ui.data-table>
    </x-ui.card>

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
