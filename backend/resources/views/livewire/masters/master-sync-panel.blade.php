{{-- Embedded at the top of every Master Data page (see MasterSyncPanel.php).
     Not routed on its own — the page owns it and supplies the card shell
     (`<x-ui.card body-class="p-0">`), so this view renders the card header and
     body flush rather than nesting a second card inside the first. --}}
@php($counts = $this->counts())
@php($lastSynced = $this->lastSyncedAt())

<div
    id="master-sync-panel"
    x-data
    x-on:master-sync-request.window="$wire.showConfirm || $wire.toggleConfirm()"
>
    <div class="ui-card-header">
        <div class="min-w-0">
            <h3 class="ui-card-title">
                <x-ui.icon name="refresh" class="h-4 w-4 text-[color:var(--brand)]" />
                ERP master sync
            </h3>
            <p class="ui-card-subtitle">Re-read sectors, departments, designations and employees from the ERP.</p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($lastSynced === null)
                <x-ui.badge variant="warning" dot>Never synced</x-ui.badge>
            @else
                <x-ui.badge variant="neutral" dot>
                    Last run&nbsp;<span class="tabular-nums">{{ $lastSynced }}</span>
                </x-ui.badge>
            @endif

            @if ($this->canSync())
                <x-ui.button
                    size="sm"
                    icon="refresh"
                    wire:click="toggleConfirm"
                    wire:loading.attr="disabled"
                    :disabled="$running || null"
                    aria-haspopup="true"
                    :aria-expanded="$showConfirm ? 'true' : 'false'"
                >
                    Sync now
                </x-ui.button>
            @else
                <span class="text-xs text-[color:var(--ink-3)]">Read-only access — you can read the master but not re-run the sync.</span>
            @endif
        </div>
    </div>

    <div class="ui-card-body space-y-4">
        <div>
            <p class="ui-section-title">Records in the ERP master</p>
            <dl class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
                @foreach ($counts as $key => $value)
                    <div class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2">
                        <dt class="text-[11px] font-semibold uppercase tracking-[0.12em] text-[color:var(--ink-3)]">
                            {{ \Illuminate\Support\Str::headline($key) }}
                        </dt>
                        <dd class="mt-0.5 text-lg font-semibold tabular-nums text-[color:var(--ink)]">{{ number_format($value) }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>

        {{-- Never synced is a state an operator has to act on, not something to
             be discovered later from an empty table. --}}
        @if ($lastSynced === null)
            <div class="flex items-start gap-2 rounded-xl border border-[color:var(--border)] border-l-[3px] border-l-[color:var(--warning)] bg-[color:var(--warning-soft)] px-3 py-2.5 text-xs text-[color:var(--warning-ink)]">
                <x-ui.icon name="alert-triangle" class="mt-0.5 h-4 w-4 shrink-0" />
                <p>
                    Never synced. Until this runs, the ERP master pages are empty and the
                    employee lookups that read them have nothing to show.
                </p>
            </div>
        @endif

        {{-- Running: the counts above are stale until the sync lands. --}}
        <div
            wire:loading.flex
            wire:target="syncNow"
            class="items-center gap-2 rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2.5 text-xs text-[color:var(--ink-2)]"
        >
            <x-ui.icon name="refresh" class="h-3.5 w-3.5 animate-spin text-[color:var(--brand)]" />
            <span>Syncing from the ERP — this can take a moment.</span>
            <div class="ml-auto hidden w-32 sm:block">
                <x-ui.skeleton class="h-1.5 w-full" />
            </div>
        </div>

        @if ($showConfirm)
            <div class="rounded-xl border border-[color:var(--border)] border-l-[3px] border-l-[color:var(--brand)] bg-[color:var(--surface-2)] p-3">
                <p class="flex items-center gap-1.5 text-sm font-semibold text-[color:var(--ink)]">
                    <x-ui.icon name="alert-circle" class="h-4 w-4 text-[color:var(--brand)]" />
                    Run the ERP master sync now?
                </p>
                <p class="mt-1 text-xs text-[color:var(--ink-2)]">
                    This re-reads the upstream master and upserts by name. Existing rows are
                    never deleted, so a record that disappears upstream stays until someone
                    removes it deliberately.
                </p>

                <div class="mt-3 flex flex-wrap items-center justify-end gap-2">
                    <x-ui.button variant="ghost" size="sm" wire:click="cancel">Cancel</x-ui.button>
                    <x-ui.button
                        size="sm"
                        icon="check"
                        wire:click="syncNow"
                        wire:loading.attr="disabled"
                        :disabled="$running || null"
                    >
                        <span wire:loading.remove wire:target="syncNow">Run sync</span>
                        <span wire:loading wire:target="syncNow">Syncing&hellip;</span>
                    </x-ui.button>
                </div>
            </div>
        @endif

        {{-- The outcome stays readable after the confirm block closes on
             success, so it sits below it rather than inside it. --}}
        @if ($lastError)
            <div class="flex items-start gap-2 rounded-xl border border-[color:var(--border)] border-l-[3px] border-l-[color:var(--danger)] bg-[color:var(--danger-soft)] px-3 py-2.5 text-xs text-[color:var(--danger-ink)]">
                <x-ui.icon name="x-circle" class="mt-0.5 h-4 w-4 shrink-0" />
                <p>{{ $lastError }}</p>
            </div>
        @elseif ($lastResult)
            <div class="flex items-start gap-2 rounded-xl border border-[color:var(--border)] border-l-[3px] border-l-[color:var(--success)] bg-[color:var(--success-soft)] px-3 py-2.5 text-xs text-[color:var(--success-ink)]">
                <x-ui.icon name="check-circle" class="mt-0.5 h-4 w-4 shrink-0" />
                <p>
                    <span class="font-semibold">Synced at {{ $lastRunAt }}</span>
                    <span aria-hidden="true">—</span>
                    {{ $this->erpSummary($lastResult) }}
                </p>
            </div>
        @endif
    </div>
</div>
