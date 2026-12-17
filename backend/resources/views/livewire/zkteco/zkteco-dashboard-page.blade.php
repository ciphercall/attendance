<div class="app-page zk-fade-in" @if(! empty($pruneProgress['active'])) wire:poll.2s="refreshNow" @else wire:poll.60s="refreshNow" @endif>
    @php
        $pruneProgress = \App\Services\ZKTeco\ZktecoPruneProcess::overlayProgress(is_array($pruneProgress ?? null) ? $pruneProgress : []);
        $pruneActive = ! empty($pruneProgress['active']);
        $prunePercent = max(0, min(100, (int) ($pruneProgress['overall_percent'] ?? 0)));
        $barWidth = $pruneActive ? max(2, $prunePercent) : $prunePercent;
        $pruneStage = $pruneProgress['stage'] ?? '';
    @endphp

    <x-zkteco.page-nav :inline="true" class="w-full flex-wrap border-0 bg-transparent p-0 shadow-none" />

    <x-ui.page-header
        eyebrow="Attendance"
        title="ZKTeco ADMS"
        :description="'Device health, access events, users and raw iclock traffic. Last refreshed '.$lastRefreshedAt.'.'"
    >
        <x-slot:actions>
            <x-ui.badge variant="success" :dot="true">Server active</x-ui.badge>
            <x-ui.button variant="secondary" size="sm" icon="refresh" wire:click="refreshNow" wire:loading.attr="disabled" wire:target="refreshNow">
                Refresh now
            </x-ui.button>
            <x-ui.button
                variant="outline"
                size="sm"
                icon="database"
                wire:click="toggleMaintenancePanel"
                :aria-expanded="$maintenancePanelOpen ? 'true' : 'false'"
            >
                {{ $maintenancePanelOpen ? 'Hide details' : 'Show details' }}
            </x-ui.button>
            <x-ui.button
                variant="primary"
                size="sm"
                icon="user-check"
                wire:click="syncUsers"
                wire:loading.attr="disabled"
                wire:target="syncUsers"
                :disabled="$syncDeviceSn === '' || ! $selectedSyncApproved"
            >
                Sync users
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="ui-kpi-grid">
        <x-ui.stat-card label="Devices" accent="brand" icon="cpu" :value="$deviceCount" :meta="$deviceMeta" />
        <x-ui.stat-card label="Access Today" accent="emerald" icon="check-circle" :value="$accessToday" meta="events today" />
        <x-ui.stat-card label="Users" accent="violet" icon="users" :value="$userCount" meta="registered" />
        <x-ui.stat-card label="Total Logs" accent="amber" icon="database" :value="$totalLogs" meta="raw log entries" />
        <x-ui.stat-card label="Alarms" accent="rose" icon="alert-circle" :value="$alarmEvents" meta="alert events" />
        <x-ui.stat-card label="Last Heartbeat" accent="cyan" icon="bolt" :value="$lastHeartbeat ?: '—'" meta="last ping" />
    </div>

    <x-ui.card
        title="Database Storage"
        subtitle="Table sizes stay in details. Daily prune progress stays on this bar even when details are closed."
        icon="database"
    >
        <x-slot:actions>
            <x-ui.button
                variant="ghost"
                size="sm"
                wire:click="toggleMaintenancePanel"
                :aria-expanded="$maintenancePanelOpen ? 'true' : 'false'"
            >
                <span>{{ $maintenancePanelOpen ? 'Hide details' : 'Show details' }}</span>
                <x-ui.icon :name="$maintenancePanelOpen ? 'chevron-up' : 'chevron-down'" class="h-4 w-4" />
            </x-ui.button>
        </x-slot:actions>

        <div class="space-y-2">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="min-w-0">
                    <p class="text-sm font-semibold zk-text-primary">{{ $pruneProgress['stage_label'] ?? 'Daily prune idle' }}</p>

                    @if ($pruneStage === 'aborted')
                        <p class="mt-1 text-xs">
                            <x-ui.badge variant="danger">{{ $pruneProgress['abort_reason_label'] ?? 'No abort reason recorded (stale worker or killed job).' }}</x-ui.badge>
                        </p>
                    @endif

                    @if ($pruneStage === 'aborted' && filled($pruneProgress['started_at_label'] ?? null))
                        <p class="mt-1 text-xs zk-text-muted">Started {{ $pruneProgress['started_at_label'] }}</p>
                    @endif

                    <p class="mt-1 text-xs zk-text-muted">
                        @if ((int) ($pruneProgress['total'] ?? 0) > 0)
                            {{ number_format((int) $pruneProgress['current']) }} / {{ number_format((int) $pruneProgress['total']) }}
                            <span class="mx-1 opacity-60">·</span>
                        @endif
                        Stored bodies: {{ number_format((int) $storedBodyRows) }}
                    </p>
                </div>

                <div class="flex items-center gap-2">
                    <x-ui.badge :variant="$pruneActive ? 'warning' : 'neutral'" :dot="$pruneActive">{{ $pruneActive ? 'Prune running' : 'Idle' }}</x-ui.badge>
                    <p class="text-xs font-medium tabular-nums zk-text-secondary">{{ $prunePercent }}%</p>
                </div>
            </div>

            <x-ui.progress :value="$barWidth" :max="100" />

            <p class="text-xs zk-text-muted">{{ $pruneProgress['eta_label'] ?? '' }} Daily prune only ANALYZE. Allocated size drops after Super Admin /zkteco-vr.php (VACUUM FULL).</p>
        </div>

        @if ($maintenancePanelOpen && ! empty($storageOverview))
            @include('livewire.zkteco.partials.database-storage-panel')
        @elseif ($maintenancePanelOpen)
            <div class="mt-4 space-y-3">
                <div class="ui-kpi-grid">
                    @for ($i = 0; $i < 6; $i++)
                        <x-ui.card>
                            <x-ui.skeleton class="h-3 w-24" />
                            <x-ui.skeleton class="mt-3 h-6 w-20" />
                            <x-ui.skeleton class="mt-3 h-2.5 w-full" />
                        </x-ui.card>
                    @endfor
                </div>
            </div>
        @else
            <p class="mt-4 text-sm zk-text-muted">Open details to inspect table sizes and run retention cleanup.</p>
        @endif
    </x-ui.card>

    <x-ui.card title="Device Health" subtitle="Live connection and registry state for every ADMS terminal." icon="cpu">
        <x-slot:actions>
            <x-ui.badge variant="neutral">{{ count($connectedDevices) }} terminals</x-ui.badge>
        </x-slot:actions>

        @if (empty($connectedDevices))
            <x-ui.empty-state icon="offline" title="No devices found" description="Devices appear here as soon as they poll the ADMS endpoints." />
        @else
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($connectedDevices as $device)
                    <div wire:key="zk-device-{{ $device['sn'] ?? $loop->index }}">
                        <x-ui.card>
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold zk-text-primary">{{ $device['name'] ?? $device['sn'] }}</p>
                                    <p class="mt-0.5 truncate font-mono text-[11px] zk-text-muted">SN {{ $device['sn'] }}</p>
                                </div>
                                <x-ui.badge :variant="$device['status_variant'] ?? 'neutral'" :dot="true">{{ $device['status_label'] ?? 'Offline' }}</x-ui.badge>
                            </div>

                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <x-ui.badge :variant="$device['registry_variant'] ?? 'neutral'">{{ $device['registry_label'] ?? 'Unregistered' }}</x-ui.badge>
                                @if (! empty($device['ip']))
                                    <span class="font-mono text-[11px] zk-text-muted">{{ $device['ip'] }}</span>
                                @endif
                            </div>

                            <p class="mt-2 text-[11px] zk-text-muted">
                                Last seen: <span class="font-mono zk-text-secondary">{{ $device['last_seen_label'] ?? 'Never' }}</span>
                            </p>
                        </x-ui.card>
                    </div>
                @endforeach
            </div>
        @endif
    </x-ui.card>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <x-ui.card title="Endpoint Traffic" subtitle="Most requested ADMS endpoints" icon="activity">
            <div class="max-h-72 space-y-3 overflow-y-auto">
                @forelse (array_slice($endpointTraffic, 0, 8) as $row)
                    <div wire:key="zk-endpoint-{{ $row['rank'] }}-{{ $row['endpoint'] }}">
                        <div class="flex items-center justify-between gap-3 text-xs">
                            <div class="flex min-w-0 items-center gap-2">
                                <span class="w-6 text-right font-mono zk-text-muted">#{{ $row['rank'] }}</span>
                                <x-ui.badge :variant="$row['method_variant'] ?? 'neutral'">{{ $row['method'] }}</x-ui.badge>
                                <span class="truncate font-mono zk-text-secondary">{{ $row['endpoint'] }}</span>
                            </div>
                            <span class="font-mono zk-text-primary">{{ $row['count'] ?? 0 }}</span>
                        </div>
                        <x-ui.progress class="mt-2" :value="(int) ($row['progress_percent'] ?? 0)" :max="100" />
                    </div>
                @empty
                    <x-ui.empty-state icon="activity" title="No endpoint activity" description="ADMS requests will show up here." />
                @endforelse
            </div>
        </x-ui.card>

        <x-ui.card title="Upload Distribution" subtitle="Attendance packets uploaded by terminals" icon="upload">
            <div id="uploadDistChartMeta" class="hidden" data-upload-stats-b64="{{ base64_encode(json_encode($uploadStats)) }}" wire:key="upload-stats-{{ md5(json_encode($uploadStats)) }}"></div>
            <div class="zk-chart-wrap h-48" wire:ignore>
                <p class="zk-chart-empty">No upload data yet</p>
                <canvas id="uploadDistChart"></canvas>
            </div>
        </x-ui.card>
    </div>

    <x-ui.card title="Sync Users" subtitle="Queue a device user sync from the dashboard" icon="user-plus">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-[1fr_auto] md:items-end">
            <x-ui.field label="Device">
                <select wire:model.live="syncDeviceSn" class="ui-select">
                    <option value="">Select device</option>
                    @foreach ($syncTargets as $target)
                        <option value="{{ $target['sn'] }}">
                            {{ $target['label'] }}
                            @if ($target['is_online'])
                                (online)
                            @endif
                            @if (! $target['is_approved'])
                                — {{ $target['registry_status'] === 'pending' ? 'pending approval' : 'not approved' }}
                            @endif
                        </option>
                    @endforeach
                </select>
            </x-ui.field>
            <x-ui.button
                wire:click="syncUsers"
                wire:loading.attr="disabled"
                wire:target="syncUsers"
                :disabled="$syncDeviceSn === '' || ! $selectedSyncApproved"
            >
                <span wire:loading.remove wire:target="syncUsers">Queue Sync</span>
                <span wire:loading wire:target="syncUsers">Queueing...</span>
            </x-ui.button>
        </div>

        @if ($syncStatusMessage !== '')
            <p class="mt-2 text-[11px] zk-text-secondary">{{ $syncStatusMessage }}</p>
        @endif

        @if ($syncDeviceSn !== '')
            @if (!empty($selectedSync) && ! $selectedSyncApproved)
                <p class="mt-3 text-[11px]">
                    <x-ui.badge variant="warning">Approve this device under Attendance Devices before queueing sync.</x-ui.badge>
                </p>
            @endif

            <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                <x-ui.card>
                    <p class="text-[11px] font-semibold uppercase tracking-wide zk-text-muted">Last seen</p>
                    <p class="mt-1 text-sm font-mono zk-text-primary">{{ $selectedSync['last_seen_label'] ?? 'Never' }}</p>
                </x-ui.card>

                <x-ui.card>
                    <p class="text-[11px] font-semibold uppercase tracking-wide zk-text-muted">Last user sync command</p>
                    @php
                        $syncCmdVariant = str_contains(strtolower((string) $lastUserQueryStatus), 'acked') ? 'success' : (str_contains(strtolower((string) $lastUserQueryStatus), 'fail') ? 'danger' : 'warning');
                    @endphp
                    <div class="mt-1 text-sm">
                        @if (!empty($lastUserQueryStatus))
                            <x-ui.badge :variant="$syncCmdVariant">{{ $lastUserQueryStatus }}</x-ui.badge>
                        @else
                            <span class="zk-text-muted">—</span>
                        @endif
                    </div>
                </x-ui.card>

                <x-ui.card>
                    <p class="text-[11px] font-semibold uppercase tracking-wide zk-text-muted">Last user import</p>
                    <p class="mt-1 text-sm font-mono zk-text-primary">{{ $lastUserImportLabel ?? '—' }}</p>
                </x-ui.card>
            </div>

            @if ($syncInitLoopDetected)
                <div class="mt-3 flex items-start gap-2 text-[11px] zk-text-secondary">
                    <x-ui.icon name="alert-triangle" class="mt-0.5 h-4 w-4 shrink-0" />
                    <p>
                        Device appears stuck in init (repeated <span class="font-mono">GET /iclock/cdata</span> with no <span class="font-mono">/iclock/getrequest</span>). Check ADMS server URL (<span class="font-mono">http://&lt;host&gt;:8111/iclock</span>) and restart the device after deploy.
                    </p>
                </div>
            @elseif ($syncEndpointWarning)
                <div class="mt-3 flex items-start gap-2 text-[11px] zk-text-secondary">
                    <x-ui.icon name="alert-circle" class="mt-0.5 h-4 w-4 shrink-0" />
                    <p>
                        Device is online but has not polled <span class="font-mono">/iclock/getrequest</span> or <span class="font-mono">/iclock/service/control</span> recently. Commands are delivered only on those endpoints — not on ping or cdata.
                    </p>
                </div>
            @endif
        @endif
    </x-ui.card>

    <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
        <div class="flex flex-wrap items-center gap-1.5">
            @foreach (['events' => 'Access Events', 'doors' => 'Door Status', 'users' => 'Users', 'logs' => 'Raw Logs'] as $key => $label)
                <button
                    type="button"
                    wire:click="$set('tab', '{{ $key }}')"
                    @class(['ui-btn-sm', 'ui-btn-primary' => $tab === $key, 'ui-btn-ghost' => $tab !== $key])
                >{{ $label }}</button>
            @endforeach
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <select wire:model.live="deviceFilter" class="ui-select !w-auto min-w-[10rem]">
                <option value="">All devices</option>
                @foreach ($deviceOptions as $device)
                    <option value="{{ $device->device_sn }}">{{ $device->device_name ?? $device->device_sn }}</option>
                @endforeach
            </select>
            @if ($tab === 'logs')
                <select wire:model.live="rawMethod" class="ui-select !w-auto min-w-[8rem]">
                    <option value="">All methods</option>
                    <option value="GET">GET</option>
                    <option value="POST">POST</option>
                </select>
            @endif
        </div>
    </div>

    @if ($tab === 'events')
        <x-ui.data-table
            :columns="9"
            :is-empty="$events->isEmpty()"
            empty-title="No access events found"
            empty-description="Events appear once a device uploads attendance records."
            empty-icon="fingerprint"
        >
            <x-slot:head>
                <tr>
                    <th>Time</th>
                    <th>Device</th>
                    <th>PIN</th>
                    <th>Event</th>
                    <th>Category</th>
                    <th>Door</th>
                    <th>Direction</th>
                    <th>Verify</th>
                    <th>Mask</th>
                </tr>
            </x-slot:head>
            @foreach ($events as $row)
                <tr wire:key="zk-event-{{ $row->id ?? $loop->index }}">
                    <td>{{ $row->event_time }}</td>
                    <td>{{ $row->device_sn }}</td>
                    <td>{{ $row->pin }}</td>
                    <td>{{ $row->event_label }}</td>
                    <td>{{ $row->event_category }}</td>
                    <td>{{ $row->door_number }}</td>
                    <td>{{ $row->in_out_label }}</td>
                    <td>{{ $row->verify_label }}</td>
                    <td>{{ $row->mask_detected ? 'Yes' : 'No' }}</td>
                </tr>
            @endforeach
            @if (method_exists($events, 'links'))
                <x-slot:footer>
                    <div class="p-3"><x-zkteco.pager :paginator="$events" /></div>
                </x-slot:footer>
            @endif
        </x-ui.data-table>
    @elseif ($tab === 'doors')
        <x-ui.data-table
            :columns="6"
            :is-empty="$statuses->isEmpty()"
            empty-title="No door status records found"
            empty-description="Door sensor snapshots appear after a device reports its status."
            empty-icon="home"
        >
            <x-slot:head>
                <tr>
                    <th>Time</th>
                    <th>Device</th>
                    <th>Sensor</th>
                    <th>Relay</th>
                    <th>Door</th>
                    <th>Alarm</th>
                </tr>
            </x-slot:head>
            @foreach ($statuses as $row)
                <tr wire:key="zk-door-{{ $row->id ?? $loop->index }}">
                    <td>{{ $row->status_time }}</td>
                    <td>{{ $row->device_sn }}</td>
                    <td>{{ $row->sensor }}</td>
                    <td>{{ $row->relay }}</td>
                    <td>{{ $row->door }}</td>
                    <td>{{ $row->alarm }}</td>
                </tr>
            @endforeach
            @if (method_exists($statuses, 'links'))
                <x-slot:footer>
                    <div class="p-3"><x-zkteco.pager :paginator="$statuses" /></div>
                </x-slot:footer>
            @endif
        </x-ui.data-table>
    @elseif ($tab === 'users')
        <x-ui.data-table
            :columns="8"
            :is-empty="$users->isEmpty()"
            empty-title="No device users found"
            empty-description="Queue a user sync or wait for the next device poll."
            empty-icon="users"
        >
            <x-slot:head>
                <tr>
                    <th>Name</th>
                    <th>PIN</th>
                    <th>Device</th>
                    <th>Employee</th>
                    <th>Status</th>
                    <th>Card</th>
                    <th>Group</th>
                    <th class="text-right">Actions</th>
                </tr>
            </x-slot:head>
            @foreach ($users as $row)
                <tr @class(['opacity-60' => $row->trashed() || ($row->status ?? '') === 'deleted']) wire:key="zk-user-{{ $row->id ?? $loop->index }}">
                    <td>{{ $row->name }}</td>
                    <td>{{ $row->pin }}</td>
                    <td>{{ $row->device_sn }}</td>
                    <td>{{ $row->employee_id }}</td>
                    <td>
                        @if ($row->trashed() || ($row->status ?? '') === 'deleted')
                            <x-ui.badge variant="danger">Deleted</x-ui.badge>
                        @else
                            {{ $row->status ?? 'active' }}
                        @endif
                    </td>
                    <td>{{ $row->card_no ?: '-' }}</td>
                    <td>{{ $row->group_id ?: 1 }}</td>
                    <td class="text-right">
                        @unless ($row->trashed() || ($row->status ?? '') === 'deleted')
                            <x-ui.action-menu label="User actions">
                                <x-ui.action-menu-item icon="edit" :wire-click="'editUser('.$row->id.')'">Edit</x-ui.action-menu-item>
                                <x-ui.action-menu-item icon="trash" danger :wire-click="'deleteUser('.$row->id.')'">Delete</x-ui.action-menu-item>
                            </x-ui.action-menu>
                        @endunless
                    </td>
                </tr>
            @endforeach
            @if (method_exists($users, 'links'))
                <x-slot:footer>
                    <div class="p-3"><x-zkteco.pager :paginator="$users" /></div>
                </x-slot:footer>
            @endif
        </x-ui.data-table>
    @else
        <x-ui.data-table
            :columns="7"
            :is-empty="$logs->isEmpty()"
            empty-title="No raw logs found"
            empty-description="Raw iclock requests appear here as devices talk to the ADMS server."
            empty-icon="file-text"
        >
            <x-slot:head>
                <tr>
                    <th>ID</th>
                    <th>Time</th>
                    <th>SN</th>
                    <th>Method</th>
                    <th>Endpoint</th>
                    <th>Query</th>
                    <th>Preview</th>
                </tr>
            </x-slot:head>
            @foreach ($logs as $row)
                <tr wire:key="zk-log-{{ $row->id ?? $loop->index }}">
                    <td>{{ $row->id }}</td>
                    <td>{{ $row->created_at }}</td>
                    <td>{{ $row->device_sn ?? $row->sn }}</td>
                    <td>{{ $row->method }}</td>
                    <td>{{ $row->endpoint }}</td>
                    <td>{{ json_encode($row->query_params) }}</td>
                    <td>@if(filled($row->raw_body) || filled($row->payload_preview)){{ \Illuminate\Support\Str::limit($row->raw_body ?? $row->payload_preview, 80) }}@else(body purged)@endif</td>
                </tr>
            @endforeach
            @if (method_exists($logs, 'links'))
                <x-slot:footer>
                    <div class="p-3"><x-zkteco.pager :paginator="$logs" /></div>
                </x-slot:footer>
            @endif
        </x-ui.data-table>
    @endif

    <x-ui.card title="Activity Timeline" subtitle="Endpoint activity over time" icon="chart">
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach([6,24,72,168] as $hours)
                    <button
                        type="button"
                        wire:click="$set('timelineHours', {{ $hours }})"
                        @class(['ui-btn-xs', 'ui-btn-primary' => $timelineHours === $hours, 'ui-btn-outline' => $timelineHours !== $hours])
                    >{{ $hours }}h</button>
                @endforeach
            </div>
        </x-slot:actions>

        <div id="timelineChartMeta" class="hidden" data-timeline-b64="{{ base64_encode(json_encode($timeline)) }}" wire:key="timeline-{{ $timelineHours }}-{{ md5(json_encode($timeline)) }}"></div>
        <div class="zk-chart-wrap h-64" wire:ignore>
            <p class="zk-chart-empty">No activity in selected range</p>
            <canvas id="timelineChart"></canvas>
        </div>
    </x-ui.card>

    @if ($showMaintenanceConfirm)
        <x-ui.modal title="Confirm daily prune" max-width="max-w-lg" close="cancelMaintenance">
            <p class="text-sm zk-text-secondary">
                This runs the same job as the {{ $pruneProgress['schedule'] ?? '03:15' }} schedule. Attendance repair runs first; if repair fails, nothing is deleted. Raw logs older than 2 days are removed. Stored bodies are nulled, then VACUUM ANALYZE. Access events stay 90 days. Allocated PostgreSQL size drops only after Super Admin /zkteco-vr.php when devices are quiet. It can take 10 or more minutes. Do not start another run while the progress bar is active.
            </p>
            <label class="mt-4 flex items-start gap-2 text-sm zk-text-primary">
                <input type="checkbox" wire:model.live="maintenanceAcknowledged" class="mt-1">
                <span>I understand repair runs first, previewed telemetry older than 2 days will be deleted, leftover raw_body values will be nulled, and this must not overlap another prune.</span>
            </label>
            <x-slot:footer>
                <x-ui.button variant="secondary" wire:click="cancelMaintenance">Cancel</x-ui.button>
                <form method="POST" action="/zkteco-pc.php">
                    @csrf
                    <input type="hidden" name="maintenance_acknowledged" value="1">
                    <button
                        type="submit"
                        @disabled(! $maintenanceAcknowledged || $maintenanceRunning || ! empty($pruneProgress['active']))
                        class="ui-btn-danger"
                    >
                        Confirm &amp; Run
                    </button>
                </form>
            </x-slot:footer>
        </x-ui.modal>
    @endif

    @if ($editingUserId)
        <x-ui.modal title="Edit Device User" max-width="max-w-lg" close="cancelEdit">
            <div class="space-y-3">
                <x-ui.field label="Name">
                    <input wire:model.defer="editingName" class="ui-input" placeholder="Name">
                </x-ui.field>
                <x-ui.field label="Status">
                    <input wire:model.defer="editingStatus" class="ui-input" placeholder="Status">
                </x-ui.field>
                <x-ui.field label="Card no">
                    <input wire:model.defer="editingCardNo" class="ui-input" placeholder="Card no">
                </x-ui.field>
                <x-ui.field label="Group ID">
                    <input wire:model.defer="editingGroupId" type="number" min="1" class="ui-input" placeholder="Group ID">
                </x-ui.field>
            </div>
            <x-slot:footer>
                <x-ui.button variant="secondary" wire:click="cancelEdit">Cancel</x-ui.button>
                <x-ui.button wire:click="saveUser">Save</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
