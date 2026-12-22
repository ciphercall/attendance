<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="Machines &amp; Attendance"
        title="{{ $deviceRow->deviceLabel() }}"
        description="Read-only device record. This page is the deep-link target for device notifications."
        :back="route('machines.attendance-devices')"
        back-label="Back to devices"
    >
        <x-slot:actions>
            <x-ui.badge :variant="$online ? 'success' : 'danger'" dot>{{ $online ? 'Online' : 'Offline' }}</x-ui.badge>
            <x-ui.badge variant="neutral">{{ $deviceRow->device_type }}</x-ui.badge>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="ui-card pcns-detail-card">
        <dl class="pcns-detail-grid">
            <div>
                <dt>Device</dt>
                <dd>{{ $deviceRow->deviceLabel() }}</dd>
            </div>
            <div>
                <dt>Type</dt>
                <dd>{{ $deviceRow->device_type }}</dd>
            </div>
            <div>
                <dt>Serial</dt>
                <dd class="ui-mono">{{ $deviceRow->device_sn ?: '—' }}</dd>
            </div>
            <div>
                <dt>Identifier</dt>
                <dd class="ui-mono">{{ $deviceRow->device_identifier ?: '—' }}</dd>
            </div>
            <div>
                <dt>Model</dt>
                <dd>{{ $deviceRow->model ?: '—' }}</dd>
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
                <dt>Status</dt>
                <dd>
                    <x-ui.badge
                        :variant="match ($deviceRow->status) { 'approved' => 'success', 'rejected' => 'danger', default => 'warning' }"
                        dot
                    >{{ ucfirst((string) $deviceRow->status) }}</x-ui.badge>
                </dd>
            </div>
            <div>
                <dt>Registered users</dt>
                <dd class="ui-mono">{{ $deviceRow->registered_users_count ?? 0 }}</dd>
            </div>
            <div>
                <dt>Last seen</dt>
                <dd>
                    @if ($lastSeen)
                        <span title="{{ $lastSeen->format('Y-m-d H:i:s') }}">{{ $lastSeen->diffForHumans() }}</span>
                    @else
                        <span class="text-[color:var(--ink-3)]">Never seen</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt>Registered</dt>
                <dd>{{ $deviceRow->created_at?->format('Y-m-d H:i') ?? '—' }}</dd>
            </div>
            @if ($hikvisionProfile)
                <div>
                    <dt>Hikvision device ID</dt>
                    <dd class="ui-mono">{{ $hikvisionProfile->device_id }}</dd>
                </div>
                <div>
                    <dt>Pending commands</dt>
                    <dd class="ui-mono">{{ $hikvisionPendingCommands }}</dd>
                </div>
            @endif
        </dl>

        <p class="ui-hint mt-4">
            Liveness is inferred from device contact: ZKTeco from the newest <code class="ui-code">/iclock</code> raw log,
            Hikvision from <code class="ui-code">last_seen_at</code>.
        </p>
    </div>
</div>
