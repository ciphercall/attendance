<div
    class="app-page zk-fade-in"
    x-data="{ view: 'timeline', confirmClear: false }"
    @keydown.escape.window="confirmClear = false"
>
    <x-ui.page-header
        eyebrow="Audit"
        title="Log Activity"
        description="System-level logs for troubleshooting and compliance."
    >
        <x-slot:actions>
            <div class="ui-tabs" role="tablist" aria-label="Log view">
                <button
                    type="button"
                    role="tab"
                    class="ui-tab"
                    :class="view === 'timeline' ? 'ui-tab-active' : 'ui-tab-idle'"
                    :aria-selected="view === 'timeline'"
                    @click="view = 'timeline'"
                >
                    <x-ui.icon name="activity" class="h-3.5 w-3.5" />
                    Timeline
                </button>
                <button
                    type="button"
                    role="tab"
                    class="ui-tab"
                    :class="view === 'table' ? 'ui-tab-active' : 'ui-tab-idle'"
                    :aria-selected="view === 'table'"
                    @click="view = 'table'"
                >
                    <x-ui.icon name="list" class="h-3.5 w-3.5" />
                    Table
                </button>
            </div>

            <x-ui.button variant="danger" size="sm" icon="trash" @click="confirmClear = true">
                Clear all
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @php
        $levelVariant = fn ($level) => match ($level) {
            'error' => 'danger',
            'warning' => 'warning',
            'debug' => 'neutral',
            default => 'info',
        };
    @endphp

    {{-- Timeline ---------------------------------------------------------- --}}
    <div x-show="view === 'timeline'">
        <x-ui.card
            title="Recent log entries"
            icon="activity"
            :subtitle="number_format($rows->total()).' recorded entries — newest first.'"
        >
            @if ($rows->isEmpty())
                <x-ui.empty-state
                    icon="file-text"
                    title="No log entries"
                    description="System errors, warnings and notices will appear here."
                />
            @else
                <div class="ui-timeline">
                    @foreach ($rows as $row)
                        <div class="ui-timeline-item" wire:key="log-timeline-{{ $row->id }}">
                            <span class="ui-timeline-dot"></span>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-ui.badge :variant="$levelVariant($row->level)">
                                    {{ strtoupper((string) $row->level) }}
                                </x-ui.badge>
                                <span class="text-xs text-[color:var(--ink-3)]">{{ $row->created_at?->diffForHumans() ?? '—' }}</span>
                            </div>
                            <p class="mt-1 text-sm text-[color:var(--ink-2)]">{{\Illuminate\Support\Str::limit((string) $row->message, 240)}}</p>
                            <p class="mt-0.5 text-[11px] text-[color:var(--ink-3)]">
                                {{ $row->user_id ? 'User #'.$row->user_id : 'System' }} · {{ $row->created_at ?? '—' }}
                            </p>
                        </div>
                    @endforeach
                </div>
            @endif

            <x-slot:footer>
                <x-zkteco.pager :paginator="$rows" />
            </x-slot:footer>
        </x-ui.card>
    </div>

    {{-- Table ------------------------------------------------------------- --}}
    <div x-show="view === 'table'" x-cloak>
        <x-ui.data-table
            :columns="4"
            :isEmpty="$rows->isEmpty()"
            :loading="true"
            empty-title="No log entries"
            empty-description="System errors, warnings and notices will appear here."
            empty-icon="file-text"
        >
            <x-slot:head>
                <tr>
                    <th scope="col">Level</th>
                    <th scope="col">Message</th>
                    <th scope="col">User</th>
                    <th scope="col">When</th>
                </tr>
            </x-slot:head>

            @foreach ($rows as $row)
                <tr wire:key="log-table-{{ $row->id }}">
                    <td>
                        <x-ui.badge :variant="$levelVariant($row->level)" dot>
                            {{ strtoupper((string) $row->level) }}
                        </x-ui.badge>
                    </td>
                    <td class="max-w-md">
                        <p class="text-[color:var(--ink-2)]">{{\Illuminate\Support\Str::limit((string) $row->message, 160)}}</p>
                    </td>
                    <td>
                        <x-ui.badge :variant="$row->user_id ? 'neutral' : 'info'">
                            {{ $row->user_id ? 'User #'.$row->user_id : 'System' }}
                        </x-ui.badge>
                    </td>
                    <td>
                        <p class="text-xs font-medium text-[color:var(--ink-2)]">{{ $row->created_at?->format('d M Y') ?? '—' }}</p>
                        <p class="text-[11px] text-[color:var(--ink-3)]">{{ $row->created_at?->format('H:i:s') ?? '' }}</p>
                    </td>
                </tr>
            @endforeach

            <x-slot:footer>
                <x-zkteco.pager :paginator="$rows" />
            </x-slot:footer>
        </x-ui.data-table>
    </div>

    {{-- Clear confirmation ------------------------------------------------ --}}
    <div x-show="confirmClear" x-cloak>
        <x-ui.modal
            title="Clear all log activity?"
            subtitle="Every stored log entry is permanently deleted."
            max-width="max-w-md"
        >
            <p class="text-sm text-[color:var(--ink-2)]">
                This removes <strong class="text-[color:var(--ink)]">{{ number_format($rows->total()) }}</strong>
                entries and cannot be undone. Copy anything you still need for troubleshooting first.
            </p>

            <x-slot:footer>
                <x-ui.button variant="secondary" @click="confirmClear = false">Cancel</x-ui.button>
                <x-ui.button variant="danger" icon="trash" wire:click="clearAll" @click="confirmClear = false">
                    Clear all logs
                </x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    </div>
</div>
