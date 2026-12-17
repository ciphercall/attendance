<div class="app-page zk-fade-in" wire:poll.30s>
    <x-ui.page-header
        eyebrow="Temporary commissioning"
        title="Hikvision Diagnostics"
        description="PushSDK readiness, device rows, recent traffic and a one-click credential fix. Remove this panel after commissioning."
    >
        <x-slot:actions>
            <a href="{{ route('machines.device-user-sync') }}" class="ui-btn ui-btn-secondary">Device User Sync</a>
            <x-ui.button variant="secondary" wire:click="$refresh">Refresh now</x-ui.button>
            <a href="{{ url('/iot/health') }}" target="_blank" rel="noreferrer" class="ui-btn ui-btn-secondary">Health endpoint</a>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="ui-surface-2 border border-amber-300/60 bg-amber-50/70 px-4 py-3 text-sm text-amber-900">
        Temporary panel: it exposes deployment and credential state to authorised users only. Remove the route, navigation entry and component after the terminal is online.
    </div>

    @if ($statusMessage !== '')
        <div class="ui-surface-2 border border-emerald-300/60 bg-emerald-50/70 px-4 py-3 text-sm text-emerald-900">{{ $statusMessage }}</div>
    @endif

    @if ($errorMessage !== '')
        <div class="ui-surface-2 border border-rose-300/60 bg-rose-50/70 px-4 py-3 text-sm text-rose-900">{{ $errorMessage }}</div>
    @endif

    @if (! $ready)
        <div class="ui-surface-2 border border-rose-300/60 bg-rose-50/70 px-4 py-3 text-sm text-rose-900">
            PushSDK is not fully ready. Review the failed checks below, then use <strong>Apply PushSDK fix</strong>.
        </div>
    @endif

    <div class="ui-kpi-grid">
        <x-ui.stat-card label="Feature" :value="config('hikvision.enabled', true) ? 'Enabled' : 'Disabled'" icon="activity" accent="brand" meta="config/hikvision.php" />
        <x-ui.stat-card label="Runtime key" :value="$keyPreview" icon="key" accent="emerald" meta="source: {{ $keySource }}" />
        <x-ui.stat-card label="File key" :value="$fileKeyPreview" icon="key" accent="brand" meta="{{ $keyMatches ? 'matches runtime' : 'cache stale' }}" />
        <x-ui.stat-card label="Device rows" :value="$devices->count()" icon="server" accent="emerald" meta="latest 20 shown" />
        <x-ui.stat-card label="Pending migrations" :value="$migrationChecks->where('ran', false)->count()" icon="database" accent="amber" meta="2026_11_11_*" />
        <x-ui.stat-card label="Pending commands" :value="$pendingCommands" icon="activity" accent="rose" meta="{{ $failedCommands }} failed" />
    </div>

    <div class="grid gap-4 xl:grid-cols-2">
        <x-ui.card title="PushSDK configuration">
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-slate-500">Runtime password</dt>
                    <dd class="font-mono">{{ $keyPreview }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Config-file password</dt>
                    <dd class="font-mono">{{ $fileKeyPreview }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Runtime username</dt>
                    <dd class="font-mono">{{ $runtimeUsername }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Config-file username</dt>
                    <dd class="font-mono">{{ $fileUsername }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-slate-500">App URL</dt>
                    <dd class="font-mono">{{ $appUrl }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-slate-500">PushSDK path</dt>
                    <dd class="font-mono break-all">/{{ $pushPath }}</dd>
                </div>
            </dl>

            @if ($keySource === 'env')
                <div class="mt-4 rounded-lg border border-amber-300/60 bg-amber-50/70 px-3 py-2 text-sm text-amber-900">
                    `HIKVISION_PUSH_PASSWORD` is overriding the seed key for new rows because `HIKVISION_PUSH_ALLOW_ENV_OVERRIDE=true`. Existing rows are unaffected; Apply fix writes the code default key to every row.
                </div>
            @endif

            @if (! $keyMatches)
                <div class="mt-4 rounded-lg border border-amber-300/60 bg-amber-50/70 px-3 py-2 text-sm text-amber-900">
                    Runtime and config-file previews differ. This is informational for new rows: existing device rows are authoritative. Apply fix writes the code default key to every row.
                </div>
            @endif
        </x-ui.card>

        <x-ui.card title="Readiness checks">
            <ul class="grid gap-2 text-sm">
                @foreach ($checks as $label => $ok)
                    <li class="flex items-center justify-between gap-3">
                        <span>{{ $label }}</span>
                        <x-ui.badge :variant="$ok ? 'success' : 'danger'">{{ $ok ? 'OK' : 'FAIL' }}</x-ui.badge>
                    </li>
                @endforeach
            </ul>
            <div class="mt-4 flex justify-end">
                <x-ui.badge :variant="$ready ? 'success' : 'danger'">{{ $ready ? 'Ready' : 'Not ready' }}</x-ui.badge>
            </div>
        </x-ui.card>
    </div>

    <x-ui.data-table
        :columns="10"
        :is-empty="$devices->isEmpty()"
        empty-title="No Hikvision device rows"
        empty-description="The terminal appears here after its first PushSDK AuthInfo request."
        empty-icon="server"
    >
        <x-slot:head>
            <tr>
                <th>Device ID</th>
                <th>PushSDK status</th>
                <th>Attendance device</th>
                <th>Approval</th>
                <th>Sector</th>
                <th>Users</th>
                <th>Last seen</th>
                <th>Login attempts</th>
                <th>Password</th>
                <th>Event pull</th>
            </tr>
        </x-slot:head>

        @foreach ($devices as $device)
            <tr>
                <td class="font-mono text-xs">{{ $device->device_id }}</td>
                <td><x-ui.badge variant="neutral">{{ $device->status }}</x-ui.badge></td>
                <td>{{ $device->attendanceDevice?->device_name ?? 'not linked' }}</td>
                <td>
                    <x-ui.badge :variant="$device->attendanceDevice?->status === 'approved' ? 'success' : 'warning'">
                        {{ $device->attendanceDevice?->status ?? 'not linked' }}
                    </x-ui.badge>
                </td>
                <td>{{ $device->attendanceDevice?->sector_id ?? '-' }}</td>
                <td>{{ $device->users_count }}</td>
                <td>{{ $device->last_seen_at?->diffForHumans() ?? 'never' }}</td>
                <td>
                    {{ $device->login_attempts }}
                    @if ($device->locked_until)
                        <span class="text-rose-600">locked until {{ $device->locked_until->format('H:i:s') }}</span>
                    @endif
                </td>
                <td>
                    <x-ui.badge :variant="filled($device->push_password) ? 'success' : 'danger'">
                        {{ filled($device->push_password) ? 'set' : 'missing' }}
                    </x-ui.badge>
                </td>
                <td>
                    <button
                        type="button"
                        class="text-xs font-semibold text-[color:var(--brand)] underline"
                        wire:click="pullEvents({{ $device->id }})"
                        wire:loading.attr="disabled"
                    >Pull events</button>
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>

    <div class="grid gap-4 xl:grid-cols-2">
        <x-ui.card title="Migrations">
            <ul class="grid gap-2 text-sm">
                @foreach ($migrationChecks as $migration)
                    <li class="flex items-center justify-between gap-3">
                        <span class="font-mono text-xs">{{ $migration['name'] }}</span>
                        <x-ui.badge :variant="$migration['ran'] ? 'success' : 'danger'">{{ $migration['ran'] ? 'Ran' : 'Pending' }}</x-ui.badge>
                    </li>
                @endforeach
            </ul>
        </x-ui.card>

        <x-ui.card title="Last 24 hours">
            <dl class="grid grid-cols-2 gap-3 text-sm">
                <div>
                    <dt class="text-slate-500">Raw PushSDK requests</dt>
                    <dd class="text-lg font-semibold">{{ $rawLogCount }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Access events</dt>
                    <dd class="text-lg font-semibold">{{ $eventCount }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Pending commands</dt>
                    <dd class="text-lg font-semibold">{{ $pendingCommands }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500">Failed commands</dt>
                    <dd class="text-lg font-semibold">{{ $failedCommands }}</dd>
                </div>
            </dl>
        </x-ui.card>
    </div>

    {{-- Command outcomes: the raw log answers "did a request arrive", never
         "what did the terminal decide about it". Filter by employee to find one
         push (e.g. the face upload) and read the firmware's own code. --}}
    <x-ui.card title="Command results" subtitle="What each terminal answered to a command, newest first">
        <div class="mb-3 flex flex-wrap items-end gap-2">
            <div>
                <label class="block text-xs font-semibold uppercase tracking-wide text-slate-500" for="commandEmployee">
                    Employee no
                </label>
                <input
                    id="commandEmployee"
                    type="text"
                    class="ui-input mt-1 w-48"
                    placeholder="e.g. 1904"
                    wire:model.live.debounce.500ms="commandEmployee"
                >
            </div>
            <p class="pb-1 text-xs text-slate-500">
                Empty lists the latest 30 commands across all terminals.
            </p>
        </div>

        <x-ui.data-table
            :columns="8"
            :is-empty="$commandRows === []"
            empty-title="No commands recorded"
            empty-description="Nothing has been queued for a terminal yet, or the filter matches no employee."
            empty-icon="activity"
        >
            <x-slot:head>
                <tr>
                    <th>Type</th>
                    <th>Device</th>
                    <th>Employee</th>
                    <th>Status</th>
                    <th>Result</th>
                    <th>Code</th>
                    <th>Message / error</th>
                    <th>Updated</th>
                </tr>
            </x-slot:head>

            @foreach ($commandRows as $command)
                <tr>
                    <td class="font-mono text-xs">{{ $command['type'] }}</td>
                    <td class="font-mono text-xs">{{ $command['device'] }}</td>
                    <td class="font-mono text-xs">{{ $command['employee'] }}</td>
                    <td>
                        <x-ui.badge :variant="match ($command['status']) {
                            'acked' => 'success',
                            'failed' => 'danger',
                            'sent' => 'info',
                            default => 'warning',
                        }">{{ $command['status'] }}</x-ui.badge>
                    </td>
                    <td class="font-mono text-xs">{{ $command['result_status'] ?? '—' }}</td>
                    <td class="font-mono text-xs">{{ $command['result_code'] }}</td>
                    <td class="max-w-[22rem] break-words text-xs">
                        {{ $command['result_message'] !== '' ? $command['result_message'] : ($command['error'] !== '' ? $command['error'] : '—') }}
                        @if ($command['result_data'] !== '')
                            <div class="mt-1 font-mono text-[11px] text-slate-500">{{ $command['result_data'] }}</div>
                        @endif
                    </td>
                    <td class="text-xs">{{ $command['updated'] }}</td>
                </tr>
            @endforeach
        </x-ui.data-table>
    </x-ui.card>

    @if ($pullMessage !== '')
        <div class="ui-surface-2 border border-emerald-300/60 bg-emerald-50/70 px-4 py-3 text-sm text-emerald-900 whitespace-pre-line">{{ $pullMessage }}</div>
    @endif

    <div class="flex flex-wrap items-center gap-2">
        <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Raw log filter</span>
        <button
            type="button"
            class="ui-btn ui-btn-secondary text-xs {{ $endpointFilter === '' ? 'ring-2 ring-[color:var(--brand)]' : '' }}"
            wire:click="setEndpointFilter('')"
        >All</button>
        @foreach ($endpointOptions as $endpoint)
            <button
                type="button"
                class="ui-btn ui-btn-secondary text-xs {{ $endpointFilter === $endpoint ? 'ring-2 ring-[color:var(--brand)]' : '' }}"
                wire:click="setEndpointFilter('{{ $endpoint }}')"
            >{{ $endpoint }}</button>
        @endforeach
    </div>

    <x-ui.data-table
        :columns="8"
        :is-empty="$rawLogs->isEmpty()"
        empty-title="No recent PushSDK requests"
        empty-description="If the terminal is configured and still shows Offline, Cloudflare or DNS/TLS is blocking it before Laravel."
        empty-icon="activity"
    >
        <x-slot:head>
            <tr>
                <th>Endpoint</th>
                <th>Device ID</th>
                <th>Content type</th>
                <th>Body</th>
                <th>Bytes</th>
                <th>Status</th>
                <th>Received</th>
                <th>Processed</th>
            </tr>
        </x-slot:head>

        @foreach ($rawLogs as $log)
            <tr>
                <td class="font-mono text-xs">{{ $log->endpoint }}</td>
                <td class="font-mono text-xs">{{ $log->device_id ?? '-' }}</td>
                <td class="font-mono text-xs">{{ data_get($log->headers, 'content-type.0', '—') }}</td>
                <td>
                    @php
                        $bodyState = match (true) {
                            filled($log->payload) => $log->payload_encrypted ? 'captured-encrypted' : 'captured',
                            $log->body_purged_at !== null => 'purged',
                            default => 'none',
                        };
                    @endphp
                    <div class="flex items-center gap-2">
                        <x-ui.badge :variant="match ($bodyState) {
                            'captured' => 'success',
                            'captured-encrypted' => 'info',
                            'purged' => 'warning',
                            default => 'neutral',
                        }">{{ match ($bodyState) {
                            'captured' => 'captured',
                            'captured-encrypted' => 'encrypted',
                            'purged' => 'purged',
                            default => 'no body',
                        } }}</x-ui.badge>
                        @if ($bodyState !== 'none')
                            <button
                                type="button"
                                class="text-xs font-semibold text-[color:var(--brand)] underline"
                                wire:click="inspect({{ $log->id }})"
                            >Inspect</button>
                        @endif
                    </div>
                </td>
                <td>{{ $log->payload_size ?? '—' }}</td>
                <td>
                    @if ($log->response_status === null)
                        —
                    @else
                        <x-ui.badge :variant="$log->response_status >= 400 ? 'danger' : 'success'">{{ $log->response_status }}</x-ui.badge>
                    @endif
                </td>
                <td>{{ $log->created_at?->format('Y-m-d H:i:s') }}</td>
                <td>{{ $log->processed_at?->format('Y-m-d H:i:s') ?? 'pending' }}</td>
            </tr>
        @endforeach
    </x-ui.data-table>

    @if ($inspection['log'] !== null)
        <x-ui.modal title="Raw PushSDK payload" :subtitle="$inspection['log']->endpoint.' · '.$inspection['log']->device_id" maxWidth="max-w-4xl" close="closeInspector">
            <div class="grid gap-4 text-sm">
                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.badge variant="neutral">#{{ $inspection['log']->id }}</x-ui.badge>
                    <x-ui.badge variant="info">{{ $inspection['body']['state_label'] }}</x-ui.badge>
                    <span class="font-mono text-xs text-slate-500">{{ $inspection['log']->created_at?->format('Y-m-d H:i:s') }}</span>
                </div>

                @if ($inspection['body']['state'] === 'purged')
                    <div class="rounded-lg border border-amber-300/60 bg-amber-50/70 px-3 py-2 text-amber-900">
                        The body was deleted right after ingest by <code>HIKVISION_RAW_LOG_PURGE</code>.
                        Set <code>HIKVISION_RAW_LOG_PURGE=false</code> to keep new payloads long enough to inspect them.
                    </div>
                @endif

                @if ($inspection['body']['error'] !== null)
                    <div class="rounded-lg border border-rose-300/60 bg-rose-50/70 px-3 py-2 text-rose-900">{{ $inspection['body']['error'] }}</div>
                @endif

                @if ($inspection['body']['available'])
                    <div>
                        <p class="ui-section-title">Request body ({{ $inspection['body']['format'] }})</p>
                        <pre class="mt-2 max-h-72 overflow-auto rounded-lg bg-slate-950 p-3 text-xs text-slate-100">{{ $inspection['body']['json'] }}</pre>
                    </div>
                @endif

                @if ($inspection['items'] !== [])
                    <div>
                        <p class="ui-section-title">Decoded event items ({{ count($inspection['items']) }})</p>
                        <div class="mt-2 grid gap-3">
                            @foreach ($inspection['items'] as $item)
                                <div class="rounded-lg border border-[color:var(--border)] p-3">
                                    <div class="flex flex-wrap items-center gap-2 text-xs">
                                        <x-ui.badge variant="neutral">{{ $item['data_format'] ?: 'noData' }}</x-ui.badge>
                                        <span class="font-mono text-slate-500">{{ $item['uuid'] }}</span>
                                        <span class="text-slate-500">{{ $item['data_bytes'] }} b</span>
                                    </div>
                                    @if ($item['decoded_json'] !== null)
                                        <pre class="mt-2 max-h-60 overflow-auto rounded bg-slate-950 p-2 text-xs text-slate-100">{{ $item['decoded_json'] }}</pre>
                                    @else
                                        <p class="mt-2 text-xs text-amber-700">Item could not be decoded into a JSON payload.</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if ($inspection['verdicts'] !== [])
                    <div>
                        <p class="ui-section-title">Attendance gates</p>
                        <p class="mt-1 text-xs text-slate-500">
                            Reported by the ingestion service itself, so this matches what the device traffic actually does.
                        </p>
                        <div class="mt-2 grid gap-2">
                            @foreach ($inspection['verdicts'] as $verdict)
                                @php
                                    $reasonLabel = match ($verdict['reason']) {
                                        'would_record' => 'Would record attendance',
                                        'not_access' => 'Blocked: not classified as an access event',
                                        'no_employee' => 'Blocked: no employee number on the event',
                                        'device_not_approved' => 'Blocked: device is not approved with a sector',
                                        'no_event_time' => 'Blocked: event has no usable timestamp',
                                        'undecodable' => 'Blocked: item data could not be decoded',
                                        'not_an_access_event' => 'Blocked: payload has no AccessControllerEvent',
                                        default => $verdict['reason'],
                                    };
                                    $reasonVariant = $verdict['reason'] === 'would_record' ? 'success' : 'danger';
                                @endphp
                                <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-[color:var(--border)] px-3 py-2">
                                    <div class="flex flex-wrap items-center gap-2 text-xs">
                                        <x-ui.badge :variant="$reasonVariant">{{ $reasonLabel }}</x-ui.badge>
                                        <span class="font-mono">major {{ $verdict['major'] }} / minor {{ $verdict['minor'] }}</span>
                                        @if (filled($verdict['inductive']))
                                            <span class="font-mono text-slate-500">inductive: {{ $verdict['inductive'] }}</span>
                                        @endif
                                        @if (filled($verdict['attendance_status']))
                                            <span class="font-mono text-slate-500">status: {{ $verdict['attendance_status'] }}</span>
                                        @endif
                                    </div>
                                    <div class="flex flex-wrap items-center gap-2 text-xs text-slate-500">
                                        <span>employee: <span class="font-mono">{{ $verdict['employee_no'] ?: '—' }}</span></span>
                                        <span>id: <span class="font-mono">{{ $verdict['employee_id'] ?? 'unmapped' }}</span></span>
                                        <span>category: <span class="font-mono">{{ $verdict['category'] ?? '—' }}</span></span>
                                        <span>{{ $verdict['event_time'] ?? 'no time' }}</span>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>

            <x-slot:footer>
                <div class="flex justify-end">
                    <x-ui.button variant="secondary" wire:click="closeInspector">Close</x-ui.button>
                </div>
            </x-slot:footer>
        </x-ui.modal>
    @endif

    @if ($skippedByReason !== [])
        <x-ui.card title="Skipped events (last 24h)">
            <div class="flex flex-wrap gap-2">
                @foreach ($skippedByReason as $reason => $count)
                    @php
                        $skipLabel = match ($reason) {
                            'no_employee' => 'No matching employee',
                            'not_access' => 'Not an access event',
                            'device_not_approved' => 'Device not approved with a sector',
                            'rejected_time' => 'Punch time rejected (device clock vs receive time)',
                            'rejected_employee' => 'No usable employee for the write',
                            'write_failed' => 'Attendance write failed — see the application log',
                            default => $reason,
                        };
                    @endphp
                    <x-ui.badge variant="danger">{{ $skipLabel }}: {{ $count }}</x-ui.badge>
                @endforeach
            </div>
            <p class="mt-2 text-xs text-slate-500">
                Every punch is stored with the gate that stopped it. "No matching employee" means the terminal's number
                is not an ERP employee id, PIN, or employee code.
            </p>
        </x-ui.card>
    @endif

    <x-ui.data-table
        :columns="8"
        :is-empty="$recentEvents->isEmpty()"
        empty-title="No parsed access events"
        empty-description="A punch should create a raw Event request and a row here when employeeNo maps to an ERP employee and the device is approved with a sector."
        empty-icon="activity"
    >
        <x-slot:head>
            <tr>
                <th>Event time</th>
                <th>Device</th>
                <th>Employee no</th>
                <th>Employee ID</th>
                <th>Category</th>
                <th>Major / minor</th>
                <th>In / out</th>
                <th>Gate</th>
            </tr>
        </x-slot:head>

        @foreach ($recentEvents as $event)
            <tr>
                <td>{{ $event->event_time?->format('Y-m-d H:i:s') }}</td>
                <td class="font-mono text-xs">{{ $event->device_id }}</td>
                <td class="font-mono text-xs">{{ $event->employee_no ?? '-' }}</td>
                <td>
                    {{ $event->employee_id ?? 'unmapped' }}
                    @if (filled($event->mapping_source))
                        <span class="text-xs text-slate-500">({{ $event->mapping_source }})</span>
                    @endif
                </td>
                <td>
                    <x-ui.badge :variant="$event->event_category === 'access' ? 'success' : 'neutral'">
                        {{ $event->event_category }}
                    </x-ui.badge>
                </td>
                <td class="font-mono text-xs">{{ $event->major_type }}/{{ $event->minor_type }}</td>
                <td>{{ $event->in_out_status === 0 ? 'In' : ($event->in_out_status === 1 ? 'Out' : 'Auto') }}</td>
                <td>
                    @if ($event->skip_reason !== null)
                        <x-ui.badge variant="danger">{{ $event->skip_reason }}</x-ui.badge>
                    @elseif (filled($event->mapping_source))
                        <x-ui.badge variant="success">recorded</x-ui.badge>
                    @else
                        {{-- Stored before skip_reason/mapping_source existed: the gate
                             outcome was never recorded, so claiming "recorded" here
                             would misrepresent a punch that may have been dropped. --}}
                        <x-ui.badge variant="neutral">pre-deploy</x-ui.badge>
                    @endif
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>

    <x-ui.card title="Apply PushSDK fix">
        <p class="text-sm text-slate-600">
            Clears the config cache, writes the code default key (<code>HikPushKey2026</code>) to every Hikvision device row, and clears login locks. Existing rows are authoritative for login, so this fixes the terminal even if an old env value is still cached. Migration 000004 remains for the next updater cycle. Use only while commissioning.
        </p>

        <label class="mt-4 flex items-center gap-3 text-sm">
            <input type="checkbox" wire:model="confirmFix" class="h-4 w-4 rounded border-slate-300">
            I understand this updates every Hikvision device row and clears the config cache.
        </label>

        <div class="mt-4 flex justify-end">
            <x-ui.button variant="primary" wire:click="applyFix" :disabled="! $confirmFix">Apply PushSDK fix</x-ui.button>
        </div>

        @if ($actionOutput !== '')
            <pre class="mt-4 max-h-64 overflow-auto rounded-lg bg-slate-950 p-3 text-xs text-slate-100">{{ $actionOutput }}</pre>
        @endif
    </x-ui.card>
</div>
