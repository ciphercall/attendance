<div class="app-page zk-fade-in" x-data="{ pane: 'delivery' }">
    <x-ui.page-header
        eyebrow="Administration"
        title="Diagnostics"
        description="Why a terminal's attendance is not arriving — delivery, then ingestion, then the log tail."
    >
        <x-slot:actions>
            <label class="flex items-center gap-2 text-xs text-[color:var(--ink-2)]">
                Terminal
                <select class="ui-input ui-input-sm" wire:model.live="device_sn">
                    @foreach ($devices as $device)
                        <option value="{{ $device['sn'] }}">{{ $device['sn'] }}@if (filled($device['name'])) — {{ $device['name'] }}@endif</option>
                    @endforeach
                    @if ($devices === [])
                        <option value="">no ZKTeco terminal registered</option>
                    @endif
                </select>
            </label>

            <label class="flex items-center gap-2 text-xs text-[color:var(--ink-2)]">
                Window
                <select class="ui-input ui-input-sm" wire:model.live="hours">
                    @foreach ([1 => '1 hour', 6 => '6 hours', 24 => '24 hours', 72 => '3 days', 168 => '7 days'] as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>

            <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="$refresh">
                <x-ui.icon name="refresh" class="h-3.5 w-3.5" />
                Refresh
            </button>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- ── 1. Delivery: did anything arrive, and what did we answer? ── --}}
    <x-ui.card
        title="Delivery"
        icon="radio"
        :subtitle="$delivery['empty'] ?? false
            ? 'No request from this terminal in the window.'
            : sprintf('%d endpoint(s); last request %s', count($delivery['endpoints'] ?? []), $delivery['last_seen_ago'] !== null ? $delivery['last_seen_ago'].' min ago' : 'unknown')"
    >
        @if ($delivery['empty'] ?? false)
            <div class="rounded-lg border border-[color:var(--danger-ink,#b91c1c)]/30 bg-[color:var(--danger-ink,#b91c1c)]/5 px-3 py-3 text-xs">
                <p class="font-semibold text-[color:var(--danger-ink,#b91c1c)]">The terminal is not reaching the app in this window.</p>
                <p class="mt-1 text-[color:var(--ink-2)]">
                    Check, on the device: Comm → Cloud Server Setting → Server Address
                    <code>attendance.ciphercall.dev</code>, port <code>443</code>, HTTPS enabled. Then confirm it can resolve DNS and
                    that no firewall blocks it. Nothing else on this page can matter until a request arrives.
                </p>
            </div>
        @else
            @unless ($delivery['response_columns'] ?? true)
                <p class="mb-3 rounded border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2 text-[11px] text-[color:var(--ink-2)]">
                    Response recording is not deployed yet — <code>php artisan migrate --force</code> adds
                    <code>response_status</code> and <code>response_preview</code> to <code>zkteco_raw_logs</code>, after which
                    this panel shows the status code and the ACK body we returned.
                </p>
            @endunless

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="text-[11px] uppercase tracking-wide text-[color:var(--ink-3)]">
                        <tr>
                            <th class="py-2 pr-3">Endpoint</th>
                            <th class="py-2 pr-3">Method</th>
                            <th class="py-2 pr-3">Hits</th>
                            <th class="py-2">Last at</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[color:var(--border)]">
                        @foreach ($delivery['endpoints'] as $row)
                            <tr wire:key="ep-{{ $row['endpoint'] }}-{{ $row['method'] }}">
                                <td class="py-2 pr-3 font-mono text-[color:var(--ink)]">{{ $row['endpoint'] }}</td>
                                <td class="py-2 pr-3">{{ $row['method'] }}</td>
                                <td class="py-2 pr-3">{{ $row['hits'] }}</td>
                                <td class="py-2 text-[color:var(--ink-2)]">{{ $row['last_at'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if (! ($delivery['upload_present'] ?? true))
                <p class="mt-3 rounded border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2 text-[11px] text-[color:var(--ink-2)]">
                    Only command polling <code>/iclock/getrequest</code> is arriving — no uploads
                    (<code>cdata</code> / <code>querydata</code> / <code>fdata</code>). The terminal is talking to us but has
                    not sent data. A <code>301</code> on the upload endpoint is the usual cause: the terminal does not
                    follow redirects on POST.
                </p>
            @endif

            <h4 class="mt-4 mb-2 text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">
                Recent uploads
            </h4>

            @if (($delivery['rows'] ?? []) === [])
                <p class="py-4 text-center text-xs text-[color:var(--ink-3)]">No upload rows in this window.</p>
            @else
                <div class="space-y-2">
                    @foreach ($delivery['rows'] as $row)
                        <div class="rounded-lg border border-[color:var(--border)] px-3 py-2" wire:key="raw-{{ $row['id'] }}">
                            <div class="flex flex-wrap items-center gap-2 text-[11px]">
                                <span class="font-mono text-[color:var(--ink)]">#{{ $row['id'] }}</span>
                                <span class="text-[color:var(--ink-3)]">{{ $row['at'] }}</span>
                                <span class="font-mono text-[color:var(--ink-2)]">{{ $row['endpoint'] }}</span>

                                @if (($row['table'] ?? '—') !== '—')
                                    <x-ui.badge variant="info">table={{ $row['table'] }}</x-ui.badge>
                                @endif

                                @if ($row['bytes'] !== null)
                                    <x-ui.badge variant="neutral">{{ $row['bytes'] }} B</x-ui.badge>
                                @endif

                                @if ($row['repeating'] ?? false)
                                    <x-ui.badge variant="warning">repeating</x-ui.badge>
                                @endif

                                @if ($row['ack'] !== null)
                                    <x-ui.badge :variant="$row['ack'] === 'ERROR' ? 'danger' : 'success'">
                                        ack: {{ $row['ack'] }}
                                    </x-ui.badge>
                                @endif

                                <x-ui.badge :variant="$row['processed'] ? 'success' : 'warning'">
                                    {{ $row['processed'] ? 'processed' : 'no rows' }}
                                </x-ui.badge>

                                @if ($row['status'] !== null)
                                    <x-ui.badge :variant="$row['status'] >= 400 ? 'danger' : 'success'">HTTP {{ $row['status'] }}</x-ui.badge>
                                @endif
                            </div>

                            @if (filled($row['preview']))
                                <pre class="mt-2 overflow-x-auto whitespace-pre-wrap break-all text-[11px] text-[color:var(--ink-2)]">{{ $row['preview'] }}</pre>
                            @else
                                <p class="mt-1 text-[11px] text-[color:var(--ink-3)]">
                                    Body was purged after a successful ingest.
                                </p>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        @endif
    </x-ui.card>

    {{-- ── 1b. Outbox: was any command ever delivered? ── --}}
    <div class="mt-4">
        <x-ui.card
            title="Command outbox"
            icon="send"
            subtitle="A blocked upload queue means no command is ever collected — this is the proof it drained."
        >
            @if ($outbox['empty'] ?? false)
                <p class="py-6 text-center text-xs text-[color:var(--ink-3)]">No commands queued for this terminal.</p>
            @else
                <div class="flex flex-wrap items-center gap-2 text-[11px]">
                    @foreach ($outbox['counts'] as $status => $total)
                        <x-ui.badge :variant="$status === 'acked' ? 'success' : ($status === 'failed' ? 'danger' : 'neutral')">
                            {{ $status }}: {{ $total }}
                        </x-ui.badge>
                    @endforeach
                </div>

                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="text-[11px] uppercase tracking-wide text-[color:var(--ink-3)]">
                            <tr>
                                <th class="py-2 pr-3">#</th>
                                <th class="py-2 pr-3">Command</th>
                                <th class="py-2 pr-3">Status</th>
                                <th class="py-2 pr-3">Queued</th>
                                <th class="py-2 pr-3">Sent</th>
                                <th class="py-2">Acked</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[color:var(--border)]">
                            @foreach ($outbox['recent'] as $command)
                                <tr wire:key="cmd-{{ $command['id'] }}">
                                    <td class="py-1.5 pr-3 font-mono">{{ $command['id'] }}</td>
                                    <td class="py-1.5 pr-3">{{ $command['type'] }}</td>
                                    <td class="py-1.5 pr-3">
                                        <x-ui.badge :variant="$command['status'] === 'acked' ? 'success' : ($command['status'] === 'failed' ? 'danger' : 'neutral')">
                                            {{ $command['status'] }}
                                        </x-ui.badge>
                                    </td>
                                    <td class="py-1.5 pr-3 text-[color:var(--ink-3)]">{{ $command['created_at'] ?? '—' }}</td>
                                    <td class="py-1.5 pr-3 text-[color:var(--ink-3)]">{{ $command['sent_at'] ?? '—' }}</td>
                                    <td class="py-1.5 text-[color:var(--ink-3)]">{{ $command['acked_at'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.card>
    </div>

    {{-- ── 2. Ingestion: did the upload become rows? ── --}}
    <div class="mt-4">
        <x-ui.card
            title="Ingestion"
            icon="database"
            subtitle="Where a stored punch can be dropped before it becomes attendance."
        >
            @if ($ingestion['empty'] ?? false)
                <p class="py-6 text-center text-xs text-[color:var(--ink-3)]">Select a terminal above.</p>
            @else
                <dl class="grid grid-cols-2 gap-3 text-xs sm:grid-cols-4">
                    <div class="rounded-lg border border-[color:var(--border)] px-3 py-2">
                        <dt class="text-[11px] text-[color:var(--ink-3)]">Access events</dt>
                        <dd class="mt-1 text-lg font-semibold text-[color:var(--ink)]">{{ $ingestion['events'] }}</dd>
                    </div>
                    <div class="rounded-lg border border-[color:var(--border)] px-3 py-2">
                        <dt class="text-[11px] text-[color:var(--ink-3)]">Attendance requests</dt>
                        <dd class="mt-1 text-lg font-semibold text-[color:var(--ink)]">{{ $ingestion['requests'] }}</dd>
                    </div>
                    <div class="rounded-lg border border-[color:var(--border)] px-3 py-2">
                        <dt class="text-[11px] text-[color:var(--ink-3)]">Punch stamped ahead of server</dt>
                        <dd class="mt-1 text-lg font-semibold {{ $ingestion['future'] > 0 ? 'text-[color:var(--danger-ink,#b91c1c)]' : 'text-[color:var(--ink)]' }}">
                            {{ $ingestion['future'] }}
                        </dd>
                    </div>
                    <div class="rounded-lg border border-[color:var(--border)] px-3 py-2">
                        <dt class="text-[11px] text-[color:var(--ink-3)]">PINs with no ERP employee</dt>
                        <dd class="mt-1 text-lg font-semibold {{ $ingestion['orphans'] > 0 ? 'text-[color:var(--danger-ink,#b91c1c)]' : 'text-[color:var(--ink)]' }}">
                            {{ $ingestion['orphans'] }}
                        </dd>
                    </div>
                </dl>

                <div class="mt-3 flex flex-wrap items-center gap-2 text-[11px]">
                    <span class="text-[color:var(--ink-3)]">Events by category:</span>
                    @forelse ($ingestion['by_category'] as $category => $count)
                        <x-ui.badge :variant="$category === 'access' ? 'success' : 'neutral'">{{ $category ?? 'unset' }} · {{ $count }}</x-ui.badge>
                    @empty
                        <span class="text-[color:var(--ink-3)]">none</span>
                    @endforelse
                    <span class="text-[color:var(--ink-3)]">·</span>
                    <span class="text-[color:var(--ink-3)]">{{ $ingestion['pins_seen'] }} distinct PIN(s)</span>
                </div>

                @if ($ingestion['future'] > 0)
                    <p class="mt-3 rounded border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2 text-[11px] text-[color:var(--ink-2)]">
                        A punch stamped <strong>after</strong> the server clock is discarded by
                        <code>isUnusableMachinePunchTime()</code> and never becomes attendance. This is what a
                        power-cycled terminal with a drifted clock looks like. Correct the device clock, then re-run
                        <code>php artisan zkteco:repair-attendance-requests</code>.
                    </p>
                @endif

                @if ($ingestion['orphans'] > 0)
                    <p class="mt-3 rounded border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2 text-[11px] text-[color:var(--ink-2)]">
                        These PINs punched but match no <code>erp_employees</code> row, so the punch is stored and then
                        rejected. Sample: <span class="font-mono">{{ implode(', ', $ingestion['orphan_sample']) }}</span>
                    </p>
                @endif

                @if ($ingestion['events'] === 0)
                    <p class="mt-3 rounded border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2 text-[11px] text-[color:var(--ink-2)]">
                        No access events at all. If Delivery above shows uploads arriving with <code>no rows</code>, the body
                        did not parse — search the log below for <code>zkteco.rtlog_parsed_zero</code>, which records the
                        field names the parser actually saw.
                    </p>
                @endif
            @endif
        </x-ui.card>
    </div>

    {{-- ── 3. Logs: bounded tail, never the whole file ── --}}
    <div class="mt-4">
        <x-ui.card
            title="Application log"
            icon="file-text"
            :subtitle="sprintf('%s — tail of %d line(s), showing %d; last written %s', $logs['file'] ?: 'no log file', $logs['tail_lines'], $logs['shown'], $logs['file_modified'] ?? 'unknown')"
        >
            <div class="flex flex-wrap items-end gap-3">
                <label class="flex items-center gap-2 text-xs text-[color:var(--ink-2)]">
                    File
                    <select class="ui-input ui-input-sm" wire:model.live="log_file">
                        @foreach ($logFiles as $file)
                            <option value="{{ $file['name'] }}">{{ $file['name'] }} ({{ number_format($file['size'] / 1024, 1) }} KB)</option>
                        @endforeach
                        @if ($logFiles === [])
                            <option value="">no log files found</option>
                        @endif
                    </select>
                </label>

                <label class="flex items-center gap-2 text-xs text-[color:var(--ink-2)]">
                    Level
                    <select class="ui-input ui-input-sm" wire:model.live="log_level">
                        <option value="">any</option>
                        <option value="ERROR">ERROR</option>
                        <option value="WARNING">WARNING</option>
                        <option value="INFO">INFO</option>
                        <option value="DEBUG">DEBUG</option>
                    </select>
                </label>

                <label class="flex items-center gap-2 text-xs text-[color:var(--ink-2)]">
                    Keyword
                    <input type="text" class="ui-input ui-input-sm" placeholder="rtlog_parsed_zero" wire:model.live.debounce.500ms="log_keyword" />
                </label>

                <label class="flex items-center gap-2 text-xs text-[color:var(--ink-2)]">
                    Lines
                    <select class="ui-input ui-input-sm" wire:model.live="log_lines">
                        @foreach ([100, 300, 600, 1000] as $count)
                            <option value="{{ $count }}">{{ $count }}</option>
                        @endforeach
                    </select>
                </label>
            </div>

            <p class="mt-2 text-[11px] text-[color:var(--ink-3)]">
                Only the last 512 KB of the file is read, so this stays fast on a huge log. Credential values are masked.
            </p>

            @if (($logs['lines'] ?? []) === [])
                <p class="py-6 text-center text-xs text-[color:var(--ink-3)]">No matching lines.</p>
            @else
                <pre class="mt-3 max-h-[32rem] overflow-auto whitespace-pre-wrap break-all rounded-lg bg-[color:var(--surface-2)] p-3 text-[11px] leading-relaxed text-[color:var(--ink-2)]">{{ implode("\n", $logs['lines']) }}</pre>
            @endif
        </x-ui.card>
    </div>
</div>
