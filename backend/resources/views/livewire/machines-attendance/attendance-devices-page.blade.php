<div class="app-page zk-fade-in" wire:poll.20s>
    <x-ui.page-header
        eyebrow="Machines &amp; Attendance"
        title="Attendance Devices"
        description="Approve ZKTeco, Hikvision and Android devices with ERP sector assignment."
    >
        @if ($sectorStatus !== 'ok')
            <x-slot:actions>
                @if ($sectorStatus === 'disabled')
                    <x-ui.badge variant="warning" dot>ERP API not configured — sector list unavailable</x-ui.badge>
                @elseif ($sectorStatus === 'missing_session_token' || ($sectorStatus === 'fetch_failed' && blank(session('erp.auth.token'))))
                    <x-ui.badge variant="warning" dot>ERP session not available — log out and log in again</x-ui.badge>
                @else
                    <x-ui.badge variant="warning" dot>ERP sectors unavailable for your account</x-ui.badge>
                @endif
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    <div class="ui-kpi-grid">
        <x-ui.stat-card label="Devices" :value="$totals['total']" icon="cpu" accent="brand" meta="Registered in your scope" />
        <x-ui.stat-card label="Approved" :value="$totals['approved']" icon="badge-check" accent="emerald" meta="Active attendance sources" />
        <x-ui.stat-card label="Pending" :value="$totals['pending']" icon="clock" accent="amber" meta="Waiting for a sector" />
        <x-ui.stat-card label="Rejected" :value="$totals['rejected']" icon="x-circle" accent="rose" meta="Blocked from punching" />
    </div>

    <x-ui.data-table
        :columns="6"
        :is-empty="$rows->isEmpty()"
        empty-title="No devices registered"
        empty-description="Devices appear here after the first ZKTeco ping, Hikvision PushSDK contact or Android login."
        empty-icon="cpu"
    >
        <x-slot:head>
            <tr>
                <th>Device</th>
                <th>Sector</th>
                <th>Users</th>
                <th>Status</th>
                <th>Last seen</th>
                <th class="text-right">Actions</th>
            </tr>
        </x-slot:head>

        @foreach ($rows as $row)
            @php
                $sectorEntry = $sectorLabels[(int) $row->sector_id] ?? null;
                $deviceName = $row->device_name ?? $row->device_sn ?? $row->device_identifier ?? 'Unnamed device';
                $statusVariant = match ($row->status) {
                    'approved' => 'success',
                    'rejected' => 'danger',
                    default => 'warning',
                };
                $lastSeen = $row->updated_at ?? $row->created_at;
            @endphp
            <tr wire:key="attendance-device-row-{{ $row->id }}">
                <td>
                    <div class="flex items-center gap-2.5">
                        <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)] text-[color:var(--ink-2)]">
                            <x-ui.icon :name="$row->device_type === 'zkteco' ? 'cpu' : 'scan-face'" class="h-4 w-4" />
                        </span>
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5">
                                <p class="truncate text-[13px] font-semibold text-[color:var(--ink)]">{{ $deviceName }}</p>
                                <x-ui.badge variant="neutral">{{ $row->device_type }}</x-ui.badge>
                            </div>
                            <p class="ui-mono truncate text-[11px] text-[color:var(--ink-3)]">{{ $row->device_identifier ?? $row->device_sn ?? '—' }}</p>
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
                    <p class="mt-1 text-[11px] text-[color:var(--ink-3)]">{{ $row->device_type }}</p>
                </td>
                <td class="whitespace-nowrap text-[12px]">
                    @if ($lastSeen)
                        <span title="{{ \Illuminate\Support\Carbon::parse($lastSeen)->format('Y-m-d H:i') }}">{{ \Illuminate\Support\Carbon::parse($lastSeen)->diffForHumans() }}</span>
                    @else
                        <span class="text-[color:var(--ink-3)]">Never</span>
                    @endif
                </td>
                <td class="text-right">
                    <x-ui.action-menu>
                        <x-ui.action-menu-item icon="eye" wire-click="openDetail({{ $row->id }})">Review</x-ui.action-menu-item>
                        <x-ui.action-menu-item :href="route('machines.device-user-sync', ['device' => $row->id])" icon="users">Sync users</x-ui.action-menu-item>
                        @if ($canApprove)
                            <div class="ui-dropdown-divider"></div>
                            <x-ui.action-menu-item icon="check-circle" wire-click="openApprove({{ $row->id }})">Approve</x-ui.action-menu-item>
                            <x-ui.action-menu-item icon="x-circle" danger wire-click="reject({{ $row->id }})">Reject</x-ui.action-menu-item>
                            <div class="ui-dropdown-divider"></div>
                            <x-ui.action-menu-item icon="trash" danger wire-click="remove({{ $row->id }})">Delete</x-ui.action-menu-item>
                        @endif
                    </x-ui.action-menu>
                </td>
            </tr>
        @endforeach

        <x-slot:footer>
            <x-zkteco.pager :paginator="$rows" />
        </x-slot:footer>
    </x-ui.data-table>

    @if ($showApproveModal)
        <x-ui.modal
            title="Assign sector and approve"
            subtitle="Only one approved ZKTeco device is allowed per sector."
            close="closeApproveModal"
        >
            <x-ui.field label="Sector" hint="The sector decides which employees this device may serve.">
                <x-ui.select wire:model="approveSectorId">
                    <option value="0">Select sector</option>
                    @foreach ($sectors as $sector)
                        @php
                            $modalSectorCode = $sector['sectorCode'] ?? null;
                        @endphp
                        <option value="{{ $sector['id'] }}">
                            {{ $sector['name'] }}@if ($modalSectorCode !== null && $modalSectorCode !== '') ({{ $modalSectorCode }})@endif
                        </option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>

            @if ($sectorStatus !== 'ok')
                <p class="mt-3 text-xs font-medium text-[color:var(--warning-ink)]">
                    The ERP sector list is unavailable, so approval may be rejected by the server.
                </p>
            @endif

            <x-slot:footer>
                <x-ui.button variant="secondary" size="sm" wire:click="closeApproveModal">Cancel</x-ui.button>
                <x-ui.button size="sm" icon="check" wire:click="confirmApprove">Approve device</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif

    @if ($detail !== null)
        @php
            $detailSector = $sectorLabels[(int) $detail->sector_id] ?? null;
            $detailName = $detail->device_name ?? $detail->device_sn ?? $detail->device_identifier ?? 'Unnamed device';
            $detailStatusVariant = match ($detail->status) {
                'approved' => 'success',
                'rejected' => 'danger',
                default => 'warning',
            };
        @endphp

        <x-ui.drawer :title="$detailName" :subtitle="'Device #'.$detail->id">
            <div class="flex flex-col gap-4">
                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.badge :variant="$detailStatusVariant" dot>{{ ucfirst((string) $detail->status) }}</x-ui.badge>
                    <x-ui.badge variant="neutral">{{ $detail->device_type }}</x-ui.badge>
                    @if ($detailSector !== null)
                        <x-ui.badge variant="brand">{{ $detailSector['name'] }}</x-ui.badge>
                        @if ($detailSector['code'] !== null)
                            <x-ui.badge variant="neutral" class="ui-mono">{{ $detailSector['code'] }}</x-ui.badge>
                        @endif
                    @endif
                </div>

                <div class="ui-surface-2 rounded-xl border border-[color:var(--border)] p-3">
                    <p class="ui-section-title">Identification</p>
                    <dl class="mt-2 grid gap-2 sm:grid-cols-2">
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Identifier</dt>
                            <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $detail->device_identifier ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Serial</dt>
                            <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $detail->device_sn ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Registered users</dt>
                            <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $detail->registered_users_count ?? 0 }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Sector</dt>
                            <dd class="text-sm text-[color:var(--ink)]">
                                {{ $detailSector['name'] ?? 'Not assigned yet' }}@if ($detailSector !== null && $detailSector['code'] !== null) <span class="ui-mono">({{ $detailSector['code'] }})</span>@endif
                            </dd>
                        </div>
                    </dl>
                </div>

                <div class="ui-surface-2 rounded-xl border border-[color:var(--border)] p-3">
                    <p class="ui-section-title">Activity</p>
                    <dl class="mt-2 grid gap-2 sm:grid-cols-2">
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Registered</dt>
                            <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $detail->created_at ? \Illuminate\Support\Carbon::parse($detail->created_at)->format('M j, Y H:i') : '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Last seen</dt>
                            <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $detail->updated_at ? \Illuminate\Support\Carbon::parse($detail->updated_at)->format('M j, Y H:i') : '—' }}</dd>
                        </div>
                    </dl>
                </div>

                @if ($hikvisionProfile !== null)
                    <div class="ui-surface-2 rounded-xl border border-[color:var(--border)] p-3">
                        <p class="ui-section-title">Hikvision PushSDK</p>
                        <dl class="mt-2 grid gap-2 sm:grid-cols-2">
                            <div>
                                <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Device ID</dt>
                                <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $hikvisionProfile->device_id }}</dd>
                            </div>
                            <div>
                                <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Protocol</dt>
                                <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $hikvisionProfile->protocol_version ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Firmware</dt>
                                <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $hikvisionProfile->firmware ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Last heartbeat</dt>
                                <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $hikvisionProfile->last_seen_at?->format('M j, Y H:i') ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Pending commands</dt>
                                <dd class="ui-mono text-sm text-[color:var(--ink)]">{{ $hikvisionPendingCommands }}</dd>
                            </div>
                            <div>
                                <dt class="text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Data encryption</dt>
                                <dd class="text-sm text-[color:var(--ink)]">{{ $hikvisionProfile->data_encryption ? 'Enabled' : 'Optional' }}</dd>
                            </div>
                        </dl>
                    </div>
                    <p class="text-xs text-[color:var(--ink-3)]">Hikvision punches only create attendance after this device is approved with a sector. Multiple Hikvision terminals may share a sector.</p>
                @elseif ($detail->device_type === 'zkteco')
                    <p class="text-xs text-[color:var(--ink-3)]">Approving a ZKTeco device reserves its sector — one approved reader per sector.</p>
                @endif
            </div>

            <x-slot:footer>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <x-ui.button variant="ghost" size="sm" icon="x" wire:click="closeDrawer">Close</x-ui.button>
                    <div class="flex flex-wrap items-center gap-2">
                        <a href="{{ route('machines.device-user-sync', ['device' => $detail->id]) }}" class="ui-btn-secondary ui-btn-sm">
                            <x-ui.icon name="users" class="h-3.5 w-3.5" />
                            Sync users
                        </a>
                        @if ($canApprove)
                            <x-ui.button variant="success" size="sm" icon="check-circle" wire:click="openApprove({{ $detail->id }})">Approve</x-ui.button>
                            <x-ui.button variant="secondary" size="sm" icon="x-circle" wire:click="reject({{ $detail->id }})">Reject</x-ui.button>
                            <x-ui.button variant="danger" size="sm" icon="trash" wire:click="remove({{ $detail->id }})">Delete</x-ui.button>
                        @endif
                    </div>
                </div>
            </x-slot:footer>
        </x-ui.drawer>
    @endif
</div>
