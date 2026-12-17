<div
    class="app-page zk-fade-in"
    x-data="{ view: 'timeline', confirmClear: false }"
    @keydown.escape.window="confirmClear = false"
>
    <x-ui.page-header
        eyebrow="Audit"
        title="User Activity"
        description="Audit trail of user actions across modules."
    >
        <x-slot:actions>
            <div class="ui-tabs" role="tablist" aria-label="Activity view">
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
                    <x-ui.icon name="grid" class="h-3.5 w-3.5" />
                    Table
                </button>
            </div>

            <x-ui.button variant="danger" size="sm" icon="trash" @click="confirmClear = true">
                Clear all
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Timeline ---------------------------------------------------------- --}}
    <div x-show="view === 'timeline'">
        <x-ui.card
            title="Recent activity"
            icon="activity"
            :subtitle="number_format($rows->total()).' recorded entries — newest first.'"
        >
            @if ($rows->isEmpty())
                <x-ui.empty-state
                    icon="activity"
                    title="No activity yet"
                    description="Actions taken by users will appear here as they happen."
                />
            @else
                <div class="ui-timeline">
                    @foreach ($rows as $row)
                        <div class="ui-timeline-item" wire:key="utmeline-{{ $row->id }}">
                            <span class="ui-timeline-dot"></span>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-semibold text-[color:var(--ink)]">{{ $row->action }}</span>
                                @if ($row->subject_type)
                                    <x-ui.badge variant="neutral">
                                        {{ class_basename($row->subject_type) }} #{{ $row->subject_id }}
                                    </x-ui.badge>
                                @else
                                    <x-ui.badge variant="neutral">No subject</x-ui.badge>
                                @endif
                                <span class="text-[11px] text-[color:var(--ink-3)]">{{ $row->created_at?->diffForHumans() ?? '—' }}</span>
                            </div>
                            <p class="mt-0.5 text-xs text-[color:var(--ink-3)]">
                                {{ $row->user_id ? 'User #'.$row->user_id : 'System' }}
                                · {{ $row->created_at ?? '—' }}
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
            empty-title="No activity yet"
            empty-description="Actions taken by users will appear here as they happen."
            empty-icon="activity"
        >
            <x-slot:head>
                <tr>
                    <th scope="col">User</th>
                    <th scope="col">Action</th>
                    <th scope="col">Subject</th>
                    <th scope="col">When</th>
                </tr>
            </x-slot:head>

            @foreach ($rows as $row)
                <tr wire:key="utable-{{ $row->id }}">
                    <td>
                        <x-ui.badge :variant="$row->user_id ? 'neutral' : 'info'" :dot="! $row->user_id">
                            {{ $row->user_id ? 'User #'.$row->user_id : 'System' }}
                        </x-ui.badge>
                    </td>
                    <td class="font-medium text-[color:var(--ink)]">{{ $row->action }}</td>
                    <td>
                        @if ($row->subject_type)
                            <span class="ui-code">{{ class_basename($row->subject_type) }} #{{ $row->subject_id }}</span>
                        @else
                            <span class="ui-muted text-xs">—</span>
                        @endif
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
            title="Clear all user activity?"
            subtitle="Every recorded audit entry is permanently deleted."
            max-width="max-w-md"
        >
            <p class="text-sm text-[color:var(--ink-2)]">
                This removes <strong class="text-[color:var(--ink)]">{{ number_format($rows->total()) }}</strong>
                entries and cannot be undone. Export or note anything you still need before continuing.
            </p>

            <x-slot:footer>
                <x-ui.button variant="secondary" @click="confirmClear = false">Cancel</x-ui.button>
                <x-ui.button variant="danger" icon="trash" wire:click="clearAll" @click="confirmClear = false">
                    Clear all activity
                </x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    </div>
</div>
