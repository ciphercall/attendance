@php
    $databaseBytes = (int) ($storageOverview['database']['size_bytes'] ?? 0);
    $zktecoBytes = (int) ($storageOverview['zkteco_tables']['size_bytes'] ?? 0);
    $sharePercent = $databaseBytes > 0 ? round(($zktecoBytes / $databaseBytes) * 100, 1) : 0;
    $maxTableBytes = max(1, (int) collect($storageOverview['tables'] ?? [])->max('size_bytes'));

    $tableLabels = [
        'zkteco_raw_logs' => 'Raw audit logs',
        'zkteco_access_events' => 'Access events',
        'zkteco_device_statuses' => 'Door status snapshots',
        'zkteco_device_commands' => 'Device commands',
    ];
@endphp

<div class="space-y-6">
    <div>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h4 class="text-xs font-semibold uppercase tracking-[0.12em] zk-text-muted">Storage overview</h4>
            <span class="text-[11px] zk-text-muted">{{ count($storageOverview['tables'] ?? []) }} analytics tables</span>
        </div>

        <div class="ui-kpi-grid">
            <x-ui.stat-card
                label="Total database"
                :value="$storageOverview['database']['size_human'] ?? '0 B'"
                meta="Full PostgreSQL footprint"
                icon="database"
                accent="brand"
            />

            <x-ui.stat-card
                label="ZKTeco analytics tables"
                :value="$storageOverview['zkteco_tables']['size_human'] ?? '0 B'"
                :meta="$sharePercent.'% of total database'"
                icon="chart"
                accent="amber"
            />

            @foreach ($storageOverview['tables'] as $table)
                @php
                    $tableKey = $table['table'];
                    $sizeBytes = (int) ($table['size_bytes'] ?? 0);
                    $friendlyLabel = $tableLabels[$tableKey] ?? $tableKey;
                    $isLargest = $tableKey === 'zkteco_raw_logs';
                @endphp

                <div wire:key="zk-storage-{{ $tableKey }}">
                    <x-ui.card>
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="text-sm font-semibold zk-text-primary">{{ $friendlyLabel }}</p>
                            @if ($isLargest)
                                <x-ui.badge variant="warning">Largest</x-ui.badge>
                            @endif
                        </div>

                        <p class="mt-1 text-base font-semibold tabular-nums zk-text-primary sm:text-lg">{{ $table['size_human'] }}</p>
                        <p class="text-xs tabular-nums zk-text-muted">{{ number_format((int) $table['row_count']) }} rows</p>

                        <p class="mt-1 truncate text-[11px] zk-text-muted">
                            <span class="font-mono">{{ $tableKey }}</span>
                            <span class="mx-1 opacity-60">·</span>
                            <span>Pruned by <span class="font-mono">{{ $table['date_column'] }}</span></span>
                        </p>

                        <x-ui.progress class="mt-2" :value="$sizeBytes" :max="$maxTableBytes" />
                    </x-ui.card>
                </div>
            @endforeach
        </div>
    </div>

    @if ($maintenanceResult)
        <x-ui.card title="Cleanup completed" icon="check-circle">
            <p class="text-sm zk-text-secondary">
                {{ number_format((int) ($maintenanceResult['total_deleted'] ?? 0)) }} rows removed in {{ (int) ($maintenanceResult['duration_ms'] ?? 0) }} ms.
            </p>
            <ul class="mt-2 space-y-1 text-xs zk-text-muted">
                @foreach (($maintenanceResult['deleted'] ?? []) as $table => $count)
                    <li><span class="font-mono">{{ $table }}</span>: {{ number_format((int) $count) }}</li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif

    @if ($canRunMaintenance)
        @php $pruneBusy = ! empty($pruneProgress['active']); @endphp

        <x-ui.card
            title="Run daily prune"
            subtitle="Long running job — queue it and leave the progress bar alone while it runs."
            icon="bolt"
        >
            <x-slot:actions>
                <x-ui.badge variant="warning">Long running</x-ui.badge>
                @if ($maintenancePreview && $maintenanceMode === 'scheduled')
                    <x-ui.badge variant="success" :dot="true">Preview ready</x-ui.badge>
                @endif
            </x-slot:actions>

            <p class="text-xs leading-relaxed zk-text-muted">
                Same job as the {{ $pruneProgress['schedule'] ?? '03:15' }} schedule: backfill leftover packets, repair attendance, delete raw logs older than 2 days, cleanup old telemetry, purge stored bodies, then VACUUM ANALYZE. Queue it; do not start a second run while the bar is active. To shrink allocated size, open /zkteco-vr.php when devices are quiet.
            </p>

            <div class="mt-4 flex flex-wrap items-center gap-2">
                <x-ui.badge :variant="(! $maintenancePreview || $maintenanceMode !== 'scheduled') ? 'brand' : 'neutral'">1 Preview</x-ui.badge>
                <x-ui.icon name="chevron-right" class="h-4 w-4 zk-text-muted" />
                <x-ui.badge :variant="($maintenancePreview && $maintenanceMode === 'scheduled') ? 'brand' : 'neutral'">2 Confirm &amp; run</x-ui.badge>
            </div>

            @if ($maintenancePreview && $maintenanceMode === 'scheduled')
                <div class="mt-4 space-y-1 text-xs zk-text-secondary">
                    <p class="font-semibold">{{ number_format((int) ($maintenancePreview['total'] ?? 0)) }} telemetry rows would be deleted</p>
                    <p class="font-semibold">{{ number_format((int) ($maintenancePreview['bodies']['remaining'] ?? 0)) }} stored bodies would be nulled (allocated size drops after /zkteco-vr.php)</p>
                    <p>Repair runs first and aborts the job if it fails. Raw logs older than {{ (int) ($maintenancePreview['options']['raw_days'] ?? 2) }} day{{ (int) ($maintenancePreview['options']['raw_days'] ?? 2) === 1 ? '' : 's' }} are deleted. Access events stay {{ (int) ($maintenancePreview['options']['access_days'] ?? 90) }} days.</p>
                    <ul class="mt-2 space-y-1">
                        @foreach (($maintenancePreview['counts'] ?? []) as $table => $count)
                            <li>
                                <span class="font-mono">{{ $table }}</span>: {{ number_format((int) $count) }}
                                @if (! empty($maintenancePreview['cutoffs'][$table]))
                                    <span class="opacity-70">(before {{ $maintenancePreview['cutoffs'][$table] }})</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div wire:loading wire:target="previewMaintenance" class="mt-4 space-y-2">
                <x-ui.skeleton class="h-3 w-48" />
                <x-ui.skeleton class="h-3 w-64" />
                <x-ui.skeleton class="h-2.5 w-full" />
            </div>

            <x-slot:footer>
                <button
                    type="button"
                    wire:click="previewMaintenance"
                    wire:loading.attr="disabled"
                    wire:target="previewMaintenance"
                    @disabled($pruneBusy)
                    class="ui-btn-secondary text-sm"
                >
                    <span wire:loading.remove wire:target="previewMaintenance">Preview</span>
                    <span wire:loading wire:target="previewMaintenance">Calculating...</span>
                </button>
                @if ($maintenancePreview && $maintenanceMode === 'scheduled')
                    <button
                        type="button"
                        wire:click="openMaintenanceConfirm"
                        @disabled($pruneBusy)
                        class="ui-btn-danger text-sm"
                    >Confirm &amp; run</button>
                @endif
            </x-slot:footer>
        </x-ui.card>
    @else
        <x-ui.card>
            <div class="flex items-start gap-2 text-xs zk-text-secondary">
                <x-ui.icon name="lock" class="mt-0.5 h-4 w-4 shrink-0" />
                <p>Database cleanup requires the <span class="font-mono">zkteco.dashboard.maintenance</span> permission.</p>
            </div>
        </x-ui.card>
    @endif
</div>
