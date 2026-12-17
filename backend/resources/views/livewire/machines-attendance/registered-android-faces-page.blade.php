<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Machines &amp; Attendance"
        title="Registered Android Faces"
        description="Android face enrollment records scoped to your sectors."
    />

    <x-ui.data-table
        :columns="5"
        :is-empty="$rows->isEmpty()"
        empty-title="No Android devices enrolled"
        empty-description="Faces appear here once the Android attendance app registers a device."
        empty-icon="scan-face"
    >
        <x-slot:head>
            <tr>
                <th>Device</th>
                <th>Sector</th>
                <th>Users</th>
                <th>Status</th>
                <th>Enrolled</th>
            </tr>
        </x-slot:head>

        @foreach ($rows as $row)
            @php
                $sectorEntry = $sectorLabels[(int) $row->sector_id] ?? null;
                $deviceLabel = $row->device_name ?? $row->device_sn ?? $row->device_identifier ?? 'Android device';
                $statusVariant = match ($row->status) {
                    'approved' => 'success',
                    'rejected' => 'danger',
                    default => 'warning',
                };
            @endphp
            <tr wire:key="android-face-row-{{ $row->id }}">
                <td>
                    <div class="flex items-center gap-2.5">
                        <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)] text-[color:var(--ink-2)]">
                            <x-ui.icon name="scan-face" class="h-4 w-4" />
                        </span>
                        <div class="min-w-0">
                            <p class="truncate text-[13px] font-semibold text-[color:var(--ink)]">{{ $deviceLabel }}</p>
                            <p class="ui-mono truncate text-[11px] text-[color:var(--ink-3)]">{{ $row->device_identifier ?? '—' }}</p>
                        </div>
                    </div>
                </td>
                <td>
                    @if ($sectorEntry === null)
                        <span class="text-[color:var(--ink-3)]">—</span>
                    @else
                        <div class="flex flex-wrap items-center gap-1">
                            <x-ui.badge variant="brand">{{ $sectorEntry['name'] }}</x-ui.badge>
                            @if ($sectorEntry['code'] !== null)
                                <x-ui.badge variant="neutral" class="ui-mono">{{ $sectorEntry['code'] }}</x-ui.badge>
                            @endif
                        </div>
                    @endif
                </td>
                <td class="ui-mono">{{ $row->registered_users_count ?? 0 }}</td>
                <td>
                    <x-ui.badge :variant="$statusVariant" dot>{{ ucfirst((string) $row->status) }}</x-ui.badge>
                </td>
                <td class="whitespace-nowrap text-[12px] text-[color:var(--ink-3)]">
                    @if ($row->created_at)
                        <span title="{{ \Illuminate\Support\Carbon::parse($row->created_at)->format('Y-m-d H:i') }}">{{ \Illuminate\Support\Carbon::parse($row->created_at)->diffForHumans() }}</span>
                    @else
                        —
                    @endif
                </td>
            </tr>
        @endforeach

        <x-slot:footer>
            <x-zkteco.pager :paginator="$rows" />
        </x-slot:footer>
    </x-ui.data-table>
</div>
