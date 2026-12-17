<div wire:poll.30s class="print:hidden">
    <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
        <div class="min-w-0">
            <h3 class="text-sm font-semibold text-[color:var(--ink)]">Live app presence</h3>
            <p class="mt-0.5 max-w-3xl text-xs text-[color:var(--ink-3)]">
                From location pings — online (app in use), background (WorkManager / FCM), or offline (missed pings). Updates every 30s.
            </p>
        </div>
        <div class="flex items-center gap-2 text-[11px] text-[color:var(--ink-3)]">
            <span class="ui-dot ui-dot-live" aria-hidden="true"></span>
            <span>As of {{ $presence['generated_at'] }}</span>
        </div>
    </div>

    <div class="grid gap-3 lg:grid-cols-3">
        @foreach ([
            ['key' => 'online', 'title' => 'Online', 'icon' => 'wifi', 'hint' => 'Foreground ping just now', 'empty' => 'Nobody online right now'],
            ['key' => 'background', 'title' => 'App in background', 'icon' => 'moon', 'hint' => 'Background / FCM wake still reporting', 'empty' => 'No background pings'],
            ['key' => 'offline', 'title' => 'Offline', 'icon' => 'offline', 'hint' => 'No recent pings from the device', 'empty' => 'Nobody offline'],
        ] as $column)
            @php
                $rows = $presence[$column['key']];
                $sourceVariant = match ($column['key']) {
                    'online' => 'success',
                    'background' => 'warning',
                    default => 'danger',
                };
            @endphp

            <section class="report-presence-col report-presence-col--{{ $column['key'] }}">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <div class="inline-flex items-center gap-2 text-sm font-semibold text-[color:var(--ink)]">
                            <x-ui.icon :name="$column['icon']" class="h-4 w-4" />
                            {{ $column['title'] }}
                            @if ($column['key'] === 'online')
                                <span class="ui-dot ui-dot-live" aria-hidden="true"></span>
                            @endif
                        </div>
                        <p class="mt-1 text-[11px] text-[color:var(--ink-3)]">{{ $column['hint'] }}</p>
                    </div>
                    <div class="text-right">
                        <p class="text-2xl font-semibold leading-none tabular-nums text-[color:var(--ink)]">{{ $rows->count() }}</p>
                        <p class="mt-0.5 text-[10px] font-bold uppercase tracking-[0.12em] text-[color:var(--ink-3)]">{{ $rows->count() === 1 ? 'person' : 'people' }}</p>
                    </div>
                </div>

                @if ($rows->isNotEmpty())
                    <div class="mt-3 flex items-center justify-between gap-2">
                        <div class="ui-avatar-stack">
                            @foreach ($rows->take(4) as $row)
                                <x-ui.avatar :name="$row['employee_name']" size="sm" />
                            @endforeach
                        </div>
                        <span class="text-[11px] text-[color:var(--ink-3)]">
                            {{ $rows->count() > 4 ? '+'.($rows->count() - 4).' more' : 'click a card to filter' }}
                        </span>
                    </div>
                @endif

                <div class="mt-2 max-h-64 space-y-1 overflow-y-auto pr-1">
                    @forelse ($rows as $row)
                        <button
                            type="button"
                            wire:click="selectEmployee({{ $row['employee_id'] }}, @js($row['label']))"
                            class="report-presence-row"
                            title="Filter the geo report by {{ $row['employee_name'] }}"
                        >
                            <div class="flex items-start gap-2">
                                <x-ui.avatar :name="$row['employee_name']" size="sm" />

                                <div class="min-w-0 flex-1">
                                    <div class="flex items-start justify-between gap-2">
                                        <div class="min-w-0">
                                            <p class="truncate text-sm font-medium text-[color:var(--ink)]">{{ $row['employee_name'] }}</p>
                                            <p class="text-[11px] text-[color:var(--ink-3)]">PIN {{ $row['employee_id'] }}</p>
                                        </div>
                                        @if ($row['source'])
                                            <x-ui.badge :variant="$sourceVariant">{{ $row['source'] }}</x-ui.badge>
                                        @endif
                                    </div>
                                    <p class="mt-1 text-[11px] text-[color:var(--ink-2)]">{{ $row['duration_label'] }}</p>
                                </div>
                            </div>
                        </button>
                    @empty
                        <x-ui.empty-state
                            :icon="$column['icon']"
                            :title="$column['empty']"
                            description="Nothing to report from the last 24 hours of pings."
                        />
                    @endforelse
                </div>
            </section>
        @endforeach
    </div>
</div>
