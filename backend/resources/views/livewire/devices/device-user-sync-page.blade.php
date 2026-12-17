@php
    use App\Support\Devices\DeviceUserSyncStatus;

    $progress = $progress ?? [];
    $progressActive = (bool) ($progress['active'] ?? false);
    $rollupTone = fn (string $tone) => $tone;
    $selectedEmployeeCount = count($selectedEmployees);
    $selectedDeviceCount = count($selectedDevices);
@endphp

<div class="app-page app-page--flat zk-teco-page zk-fade-in" @if ($progressActive) wire:poll.2s="refreshProgress" @endif>
    <x-ui.page-header
        eyebrow="Attendance · Devices"
        title="Device User Sync"
        description="Compare ERP employees with what each terminal holds, then push users and biometrics in one run."
    >
        <x-slot:actions>
            <a href="{{ route('machines.attendance-devices') }}" class="ui-btn-secondary ui-btn-sm">
                <x-ui.icon name="cpu" class="h-3.5 w-3.5" />
                Devices
            </a>
            <button type="button" class="ui-btn-secondary ui-btn-sm" wire:click="exportCsv">
                <x-ui.icon name="download" class="h-3.5 w-3.5" />
                Export CSV
            </button>
        </x-slot:actions>
    </x-ui.page-header>

    @if ($statusMessage !== '')
        <div class="mb-4 ui-card px-4 py-3 text-sm {{ $statusTone === 'warning' ? 'text-[color:var(--warning-ink,#92400e)]' : 'text-[color:var(--ink-2)]' }}">
            {{ $statusMessage }}
        </div>
    @endif

    <x-reports.kpi-grid :items="[
        ['label' => 'Devices', 'value' => $kpis['devices'], 'meta' => $kpis['zkteco'].' ZKTeco · '.$kpis['hikvision'].' Hikvision', 'accent' => 'brand', 'icon' => 'cpu'],
        ['label' => 'Registered on devices', 'value' => $kpis['registered_users'], 'meta' => 'sum of every roster', 'accent' => 'emerald', 'icon' => 'users'],
        ['label' => 'Pending commands', 'value' => $kpis['pending_commands'], 'meta' => 'live backlog, all devices', 'accent' => 'amber', 'icon' => 'clock'],
        ['label' => 'Failed commands', 'value' => $kpis['failed_commands'], 'meta' => 'failed in the last 24h', 'accent' => 'rose', 'icon' => 'alert-triangle'],
    ]" />

    {{-- ── Side by side: ERP employees vs per-device rosters ──────────────── --}}
    <div class="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-2">
        <div class="min-w-0">
        <x-ui.card title="ERP employees" icon="users" :subtitle="$employees->total().' in scope'">
            <div class="flex flex-col gap-2 sm:flex-row">
                <input type="search" class="ui-input w-full" wire:model.live.debounce.300ms="employee_search" placeholder="Search by name, employee id or PIN">
                <select class="ui-select sm:w-52" wire:model.live="sector_id">
                    <option value="0">All sectors</option>
                    @foreach ($sectors as $sector)
                        <option value="{{ $sector->id }}">{{ $sector->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="mt-3 flex flex-wrap items-center gap-2 text-xs">
                <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="selectEmployeesOnPage">Select page</button>
                <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="clearSelection">Clear</button>
                <span class="text-[color:var(--ink-3)]">{{ $selectedEmployeeCount }} selected</span>
            </div>

            <div class="mt-2 max-h-[26rem] divide-y divide-[color:var(--border)] overflow-y-auto">
                @forelse ($employees as $employee)
                    @php($eid = (int) $employee->erp_employee_id)
                    <label class="flex cursor-pointer items-start gap-2 py-2" wire:key="emp-{{ $eid }}">
                        <input type="checkbox" class="mt-0.5 h-4 w-4" value="{{ $eid }}" wire:model.live="selectedEmployees">
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-medium text-[color:var(--ink)]">{{ $employee->deviceDisplayName() }}</span>
                            <span class="block truncate text-[11px] text-[color:var(--ink-3)]">
                                @if (filled($employee->designation_name)) {{ $employee->designation_name }}@else #{{ $eid }}@endif
                            </span>
                        </span>
                    </label>
                @empty
                    <p class="py-6 text-center text-sm text-[color:var(--ink-3)]">No employee matches this search.</p>
                @endforelse
            </div>

            <div class="mt-2"><x-zkteco.pager :paginator="$employees" /></div>
        </x-ui.card>
        </div>

        <div class="min-w-0">
        <x-ui.card title="Registered on devices" icon="cpu" :subtitle="$devices->count().' approved device(s)'">
            {{-- Device-first sync: pick the devices, not the employees. Active staff only. --}}
            <div class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2,#f8fafc)] p-2.5">
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" class="ui-btn-primary ui-btn-xs" wire:click="syncAllDevices" wire:loading.attr="disabled" wire:target="syncAllDevices">
                        Sync all devices
                    </button>
                    <button type="button" class="ui-btn ui-btn-xs" wire:click="syncSelectedDevices" wire:loading.attr="disabled" wire:target="syncSelectedDevices">
                        Sync selected devices
                    </button>
                    @if ($confirmPurge)
                        <span class="text-[11px] font-semibold text-[color:var(--warning-ink,#b45309)]">Remove every user who is not an active employee?</span>
                        <button type="button" class="ui-btn-danger ui-btn-xs" wire:click="purgeInactive" wire:loading.attr="disabled" wire:target="purgeInactive">Yes, purge</button>
                        <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="cancelPurgeInactive">Cancel</button>
                    @else
                        <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="armPurgeInactive">Purge inactive</button>
                    @endif

                    @if ($confirmErpSync)
                        <span class="text-[11px] font-semibold text-[color:var(--warning-ink,#b45309)]">Sync the ERP directory now? Employees missing from HRM's approved list are marked terminated.</span>
                        <button type="button" class="ui-btn-primary ui-btn-xs" wire:click="runErpSync" wire:loading.attr="disabled" wire:target="runErpSync">Yes, sync</button>
                        <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="cancelErpSync">Cancel</button>
                    @else
                        <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="armErpSync" wire:loading.attr="disabled" wire:target="armErpSync">Sync ERP employees</button>
                    @endif
                </div>
                <p class="mt-1 text-[11px] text-[color:var(--ink-3)]">
                    Syncs every <strong>active</strong> employee onto {{ $selectedDeviceCount > 0 ? 'the '.$selectedDeviceCount.' selected device(s)' : 'all devices' }}. Offline devices are retried automatically. “Sync ERP employees” only refreshes the ERP directory from HRM — it does not push users or faces to any device.
                </p>
                <p class="mt-0.5 text-[11px] text-[color:var(--ink-3)]">{{ $erpSyncLine }}</p>
            </div>

            <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="selectAllDevices">Select all devices</button>
                <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="verifyOnDevices">Verify roster</button>
                <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="rebuildRoster" wire:loading.attr="disabled" wire:target="rebuildRoster">Rebuild roster</button>
                @if ($confirmLegacyNames)
                    <span class="text-[11px] font-semibold text-[color:var(--warning-ink,#b45309)]">Re-push names still stored in the old format?</span>
                    <button type="button" class="ui-btn-primary ui-btn-xs" wire:click="requeueLegacyNames" wire:loading.attr="disabled" wire:target="requeueLegacyNames">Yes, re-push</button>
                    <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="cancelLegacyNames">Cancel</button>
                @else
                    <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="armLegacyNames">Re-push legacy names</button>
                @endif
                <span class="text-[color:var(--ink-3)]">{{ $selectedDeviceCount }} selected</span>
            </div>

            <div class="mt-2 max-h-[26rem] space-y-2 overflow-y-auto">
                @forelse ($devices as $device)
                    @php($did = (int) $device->id)
                    <div class="rounded-xl border border-[color:var(--border)] p-2.5" wire:key="dev-{{ $did }}">
                        <div class="flex items-start justify-between gap-2">
                            <label class="flex min-w-0 cursor-pointer items-start gap-2">
                                <input type="checkbox" class="mt-0.5 h-4 w-4" value="{{ $did }}" wire:model.live="selectedDevices">
                                <span class="min-w-0">
                                    <span class="flex items-baseline gap-2">
                                        <span class="truncate text-sm font-medium text-[color:var(--ink)]">{{ $device->deviceLabel() }}</span>
                                        <span class="shrink-0 text-[11px] text-[color:var(--ink-3)]">{{ $sectorLabels[(int) $device->sector_id] ?? 'No sector' }}</span>
                                    </span>
                                    <span class="block text-[11px] text-[color:var(--ink-3)]">
                                        {{ strtoupper((string) $device->device_type) }}
                                        @if (filled($device->model)) · {{ $device->model }}@endif
                                        {{-- The high-water mark is the most distinct PINs ever parsed from one
                                             reply: a lower bound, never the terminal's roster size. There is
                                             deliberately no delta — comparing against a lower bound is what
                                             produced the misleading "-489 on device" reading. --}}
                                        · {{ $rosterCounts[$did] ?? 0 }} in app
                                        @php($o = $observations[$did] ?? ['high_water' => null, 'at' => null])
                                        @if ($o['high_water'] === null)
                                            · roster not observed yet
                                        @else
                                            · highest seen {{ $o['high_water'] }}
                                        @endif
                                    </span>
                                </span>
                            </label>
                            <button type="button" class="ui-icon-btn" wire:click="expandDevice({{ $did }})" aria-expanded="{{ $expandedDeviceId === $did ? 'true' : 'false' }}" aria-label="Toggle roster">
                                <x-ui.icon name="chevron-right" class="h-4 w-4 transition-transform {{ $expandedDeviceId === $did ? 'rotate-90' : '' }}" />
                            </button>
                        </div>

                        @if ($expandedDeviceId === $did)
                            @php($entry = $rosters[$did] ?? ['roster' => [], 'orphans' => []])
                            <div class="mt-2 border-t border-[color:var(--border)] pt-2">
                                <p class="mb-1 text-[11px] text-[color:var(--ink-3)]">
                                    {{ count($entry['roster']) }} in app
                                    @if ($o['high_water'] !== null) · highest seen {{ $o['high_water'] }} @endif
                                    @if ($o['at'] !== null) · observed {{ $o['at'] }} @endif
                                </p>
                                @if (($entry['orphans'] ?? []) !== [])
                                    <p class="mb-1 text-[11px] font-semibold text-[color:var(--danger-ink,#b91c1c)]">
                                        {{ count($entry['orphans']) }} user(s) on this device have no ERP match.
                                    </p>
                                @endif
                                @forelse ($entry['roster'] as $user)
                                    <div class="flex items-center justify-between gap-2 py-1 text-xs">
                                        <span class="min-w-0 truncate">
                                            <span class="font-medium text-[color:var(--ink)]">{{ $user['name'] }}</span>
                                            <span class="text-[color:var(--ink-3)]"> · PIN {{ $user['pin'] }}</span>
                                            @if (($user['name_state'] ?? 'unknown') === 'not_applied')
                                                <span class="block text-[11px] text-[color:var(--ink-3)]">
                                                    sent: {{ $user['sent_name'] }}@if (filled($user['sent_bytes'] ?? null)) ({{ $user['sent_bytes'] }} bytes)@endif — device kept the old name
                                                </span>
                                            @endif
                                        </span>
                                        <span class="flex items-center gap-1">
                                            @if (($user['name_state'] ?? 'unknown') === 'applied')
                                                <x-ui.badge variant="success">Name applied</x-ui.badge>
                                            @elseif (($user['name_state'] ?? 'unknown') === 'not_applied')
                                                <x-ui.badge variant="warning">Not applied</x-ui.badge>
                                            @elseif (($user['name_source'] ?? 'device') === 'directory')
                                                {{-- Directory name only: the terminal has not reported a name yet. --}}
                                                <x-ui.badge variant="neutral">Directory name</x-ui.badge>
                                            @endif
                                            @if (! $user['in_erp'])
                                                <x-ui.badge variant="warning">Not in ERP</x-ui.badge>
                                                <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="removeOrphan({{ $did }}, '{{ $user['pin'] }}')">Remove</button>
                                            @else
                                                <x-ui.badge variant="success">Matched</x-ui.badge>
                                            @endif
                                        </span>
                                    </div>
                                @empty
                                    <p class="py-2 text-center text-xs text-[color:var(--ink-3)]">This device has not reported a roster yet. Use “Verify roster”.</p>
                                @endforelse
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="py-6 text-center text-sm text-[color:var(--ink-3)]">No approved ZKTeco/Hikvision device in scope.</p>
                @endforelse
            </div>
        </x-ui.card>
        </div>
    </div>

    {{-- ── Biometrics: what was captured, and what each same-model peer did ── --}}
    @if (! empty($biometricPanel))
        <div class="mt-4">
            <x-ui.card
                title="Biometric condition"
                icon="fingerprint"
                :subtitle="$selectedEmployeeCount === 0
                    ? 'Select employees above to load their biometrics'
                    : sprintf('%d face, %d fingerprint captured across %d employee(s)', $biometricPanel['totals']['face'] ?? 0, $biometricPanel['totals']['fingerprint'] ?? 0, $biometricPanel['totals']['employees'] ?? 0)"
            >
                {{-- Why fan-out is off for a terminal is a data problem, and the
                     fix belongs here rather than in a shell. --}}
                @if ($canManageModels)
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2">
                        <p class="text-[11px] text-[color:var(--ink-3)]">
                            Face fan-out groups terminals by model. A terminal showing
                            <span class="font-medium">model unknown</span> can only receive a face on its own.
                        </p>
                        <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="openModelRegistration()">
                            Register device models
                        </button>
                    </div>
                @endif

                @if (($biometricPanel['rows'] ?? []) === [])
                    <p class="py-6 text-center text-sm text-[color:var(--ink-3)]">Select employees above to see their biometrics.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="text-[11px] uppercase tracking-wide text-[color:var(--ink-3)]">
                                <tr>
                                    <th class="py-2 pr-3">Employee</th>
                                    <th class="py-2 pr-3">Captured</th>
                                    <th class="py-2 pr-3">Source device</th>
                                    <th class="py-2 pr-3">Same-model peers</th>
                                    <th class="py-2 pr-3">Note</th>
                                    <th class="py-2">Capture</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[color:var(--border)]">
                                @foreach ($biometricPanel['rows'] as $row)
                                    <tr wire:key="bio-{{ $row['employee_id'] }}">
                                        <td class="py-2 pr-3 font-medium text-[color:var(--ink)]">{{ $row['name'] }}</td>
                                        <td class="py-2 pr-3 text-[color:var(--ink-2)]">
                                            @if ($row['face_count'] > 0)
                                                <span class="mr-2">face ×{{ $row['face_count'] }}</span>
                                            @endif
                                            @if ($row['finger_count'] > 0)
                                                <span>fingerprint ×{{ $row['finger_count'] }}@if ($row['finger_ids'] !== []) ({{ implode(', ', $row['finger_ids']) }})@endif</span>
                                            @endif
                                            @if ($row['face_count'] === 0 && $row['finger_count'] === 0)
                                                <span class="text-[color:var(--ink-3)]">none stored</span>
                                            @endif
                                        </td>
                                        <td class="py-2 pr-3 text-[color:var(--ink-2)]">
                                            {{ $row['source_device'] ?? '—' }}
                                            @if (filled($row['captured_at']))
                                                <span class="block text-[10px] text-[color:var(--ink-3)]">{{ $row['captured_at'] }}</span>
                                            @endif
                                        </td>
                                        <td class="py-2 pr-3">
                                            @forelse ($row['peers'] as $peer)
                                                <span class="mr-1 inline-flex items-center gap-1" title="{{ $peer['error'] ?? '' }}">
                                                    <span class="text-[color:var(--ink-3)]">{{ $peer['device'] }}:</span>
                                                    @php($tone = match ($peer['state']) {
                                                        'delivered' => 'success',
                                                        'queued' => 'info',
                                                        'failed' => 'danger',
                                                        default => 'warning',
                                                    })
                                                    <x-ui.badge :variant="$tone">{{ str_replace('-', ' ', $peer['state']) }}</x-ui.badge>
                                                </span>
                                                {{-- A failure reason only in a title attribute is invisible. Say it. --}}
                                                @if ($peer['state'] === 'failed' && filled($peer['error'] ?? null))
                                                    <span class="block text-[10px] text-[color:var(--danger-ink,#b91c1c)]">{{ $peer['error'] }}</span>
                                                @endif
                                            @empty
                                                <span class="text-[color:var(--ink-3)]">
                                                    no same-model peer
                                                    @foreach ($row['excluded'] as $reason => $count)
                                                        · {{ str_replace('-', ' ', $reason) }} ({{ $count }})
                                                    @endforeach
                                                </span>
                                            @endforelse
                                        </td>
                                        <td class="py-2 text-[11px] text-[color:var(--ink-3)]">
                                            @if ($row['note'] === 'no-biometrics')
                                                No biometric captured yet — run Harvest biometrics, or capture a face here.
                                            @elseif ($row['note'] === 'zkteco-fingerprint-firmware-dependent')
                                                ZKTeco fingerprint: portable only on same-format firmware.
                                            @endif
                                        </td>
                                        <td class="py-2 align-top">
                                            {{-- Face only: a JPEG goes to Hikvision terminals. A ZKTeco
                                                 face is a different, device-bound template. --}}
                                            <button
                                                type="button"
                                                class="ui-btn-ghost ui-btn-xs whitespace-nowrap"
                                                wire:click="startFaceCapture({{ $row['employee_id'] }})"
                                            >Capture face</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <ul class="mt-3 list-disc space-y-1 pl-4 text-[11px] text-[color:var(--ink-3)]">
                    @foreach ($biometricPanel['limitations'] ?? [] as $limitation)
                        <li>{{ $limitation }}</li>
                    @endforeach
                </ul>
            </x-ui.card>
        </div>
    @endif

    {{-- ── Dynamic comparison: per employee, per device ───────────────────── --}}
    <div class="mt-4">
        <x-ui.card title="Sync condition" icon="activity" :subtitle="$selectedEmployeeCount === 0 ? 'Select employees above to load their status' : $selectedEmployeeCount.' employee(s)'">
            @if ($matrix === [])
                <p class="py-6 text-center text-sm text-[color:var(--ink-3)]">
                    Select one or more ERP employees on the left. Their per-device sync condition appears here.
                </p>
            @else
                <div class="space-y-4">
                    @foreach ($matrix as $employee)
                        <div class="rounded-xl border border-[color:var(--border)]" wire:key="matrix-{{ $employee['employee_id'] }}">
                            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-[color:var(--border)] px-3 py-2">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold text-[color:var(--ink)]">{{ $employee['name'] }}</p>
                                    <p class="text-[11px] text-[color:var(--ink-3)]">#{{ $employee['employee_id'] }}</p>
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-ui.badge :variant="$employee['rollup_tone']">{{ $employee['rollup_label'] }}</x-ui.badge>
                                    <span class="text-[11px] text-[color:var(--ink-3)]">{{ $employee['synced_devices'] }}/{{ $employee['total_devices'] }} devices</span>
                                    <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="toggleEmployee({{ $employee['employee_id'] }})">Remove</button>
                                </div>
                            </div>

                            <div class="overflow-x-auto">
                                <table class="ui-table">
                                    <thead>
                                        <tr>
                                            <th>Device</th>
                                            @foreach (DeviceUserSyncStatus::CREDENTIALS as $label)
                                                <th class="text-center">{{ $label }}</th>
                                            @endforeach
                                            <th class="text-right">Overall</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($employee['devices'] as $deviceRow)
                                            <tr wire:key="cell-{{ $employee['employee_id'] }}-{{ $deviceRow['device_id'] }}">
                                                <td>
                                                    <div class="text-sm text-[color:var(--ink)]">{{ $deviceRow['device_name'] }}</div>
                                                    <div class="text-[11px] text-[color:var(--ink-3)]">
                                                        {{ strtoupper($deviceRow['vendor']) }}@if (filled($deviceRow['model'])) · {{ $deviceRow['model'] }}@endif
                                                    </div>
                                                </td>
                                                @foreach ($deviceRow['credentials'] as $credential)
                                                    <td class="text-center">
                                                        <span
                                                            class="inline-flex items-center justify-center"
                                                            title="{{ $credential['status_label'] }}{{ $credential['at'] ? ' · '.$credential['at'] : '' }}{{ $credential['error'] ? ' · '.$credential['error'] : '' }}"
                                                        >
                                                            <x-ui.badge :variant="$credential['tone']">{{ $credential['status_label'] }}</x-ui.badge>
                                                        </span>
                                                    </td>
                                                @endforeach
                                                <td class="text-right">
                                                    <x-ui.badge :variant="$deviceRow['rollup_tone']">{{ $deviceRow['rollup_label'] }}</x-ui.badge>
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="7" class="text-center text-sm text-[color:var(--ink-3)]">No device in scope.</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>

                            <div class="flex flex-wrap items-center gap-3 border-t border-[color:var(--border)] px-3 py-2 text-[11px] text-[color:var(--ink-3)]">
                                <span>
                                    Face:
                                    <strong class="text-[color:var(--ink)]">{{ $employee['biometrics']['face_count'] > 0 ? 'stored' : 'none' }}</strong>
                                    @if ($employee['biometrics']['face_vendors'] !== [])
                                        ({{ implode(', ', $employee['biometrics']['face_vendors']) }})
                                    @endif
                                </span>
                                <span>
                                    Fingerprints:
                                    <strong class="text-[color:var(--ink)]">{{ $employee['biometrics']['fingerprint_count'] }}</strong>
                                    @if ($employee['biometrics']['finger_ids'] !== [])
                                        (fingers {{ implode(', ', $employee['biometrics']['finger_ids']) }})
                                    @endif
                                </span>
                                @if ($employee['biometrics']['captured_at'])
                                    <span>captured {{ $employee['biometrics']['captured_at'] }}</span>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>
    </div>

    {{-- ── Actions + progress ─────────────────────────────────────────────── --}}
    <div class="mt-4 ui-card p-4">
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" class="ui-btn-primary ui-btn-sm" wire:click="startSync" @disabled(! $canSync)>
                <x-ui.icon name="upload" class="h-3.5 w-3.5" />
                Sync selected → {{ $selectedDeviceCount > 0 ? $selectedDeviceCount.' device(s)' : 'all devices' }}
            </button>

            @if ($confirmAll)
                <span class="inline-flex flex-wrap items-center gap-2 rounded-lg border border-[color:var(--warning,#f59e0b)] px-2 py-1 text-xs">
                    Sync every employee to every device? This re-pushes users the terminals already hold.
                    <button type="button" class="ui-btn-primary ui-btn-xs" wire:click="startSyncAll">Yes, run it</button>
                    <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="cancelSyncAll">Cancel</button>
                </span>
            @else
                <button type="button" class="ui-btn-secondary ui-btn-sm" wire:click="armSyncAll" @disabled(! $canSync)>
                    <x-ui.icon name="layers" class="h-3.5 w-3.5" />
                    Sync ALL employees → ALL devices
                </button>
            @endif

            <button type="button" class="ui-btn-secondary ui-btn-sm" wire:click="retryFailed" @disabled(! $canSync)>
                <x-ui.icon name="rotate-ccw" class="h-3.5 w-3.5" />
                Retry failed
            </button>
            <button type="button" class="ui-btn-secondary ui-btn-sm" wire:click="diagnoseSelectedDevices" @disabled(! $canSync || $selectedDeviceCount === 0)>
                <x-ui.icon name="info" class="h-3.5 w-3.5" />
                Diagnose &amp; fix selected
            </button>
            <button type="button" class="ui-btn-secondary ui-btn-sm" wire:click="harvestBiometrics" @disabled(! $canSync)>
                <x-ui.icon name="fingerprint" class="h-3.5 w-3.5" />
                Harvest biometrics
            </button>
        </div>

        {{-- What can actually be copied, so nobody expects faces to cross vendors. --}}
        <p class="mt-2 text-[11px] text-[color:var(--ink-3)]">
            Faces copy between Hikvision terminals of the same model. ZKTeco and Hikvision never share biometrics
            (different encodings). Fingerprint copying between units depends on the firmware and is not guaranteed.
        </p>

        <div class="mt-3">
            @if ($progressActive)
                <x-ui.progress
                    :value="$progress['overall_percent']"
                    :max="100"
                    :label="($progress['stage_label'] ?? 'Working').' — '.($progress['message'] ?? '')"
                />
                <p class="mt-1 text-[11px] text-[color:var(--ink-3)]">
                    {{ $progress['queued'] ?? 0 }} queued · {{ $progress['failed'] ?? 0 }} failed
                    @if (($progress['skipped'] ?? 0) > 0)
                        · {{ $progress['skipped'] }} already in sync
                    @endif
                    @if (($progress['unreachable'] ?? 0) > 0)
                        · {{ $progress['unreachable'] }} device(s) unreachable
                    @endif
                    · {{ $progress['current'] ?? 0 }}/{{ $progress['total'] ?? 0 }} pairs
                </p>
            @elseif (($progress['stage'] ?? 'idle') === 'done')
                <x-ui.progress :value="100" :max="100" label="Last run complete" />
                <p class="mt-1 text-[11px] text-[color:var(--ink-3)]">
                    {{ $progress['queued'] ?? 0 }} queued · {{ $progress['failed'] ?? 0 }} failed
                    @if (($progress['skipped'] ?? 0) > 0)
                        · {{ $progress['skipped'] }} already in sync
                    @endif
                    @if (($progress['unreachable'] ?? 0) > 0)
                        · {{ $progress['unreachable'] }} device(s) unreachable
                    @endif.
                    Devices apply the commands on their next poll.
                </p>
            @elseif (($progress['stage'] ?? 'idle') === 'aborted')
                <x-ui.progress :value="$progress['overall_percent'] ?? 0" :max="100" label="Last run stopped" />
                <p class="mt-1 text-[11px] text-[color:var(--danger-ink,#b91c1c)]">{{ $progress['abort_reason'] ?? 'Stopped before completion.' }}</p>
            @else
                <p class="text-[11px] text-[color:var(--ink-3)]">No sync running. Queue one above; progress appears here and the devices apply it on their next poll.</p>
            @endif
        </div>
    </div>

    @if ($deviceDiagnoses !== [])
        <div class="mt-4">
            <x-ui.card title="Device diagnosis" icon="info">
                <div class="mb-3 flex items-center justify-between gap-2">
                    <p class="text-[11px] text-[color:var(--ink-3)]">
                        Same checks as <code>php artisan hikvision:doctor</code>. Resolving a terminal also repairs a stale registry link.
                    </p>
                    <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="clearDiagnoses">Clear</button>
                </div>
                <div class="overflow-x-auto">
                    <table class="ui-table">
                        <thead>
                            <tr>
                                <th>Device</th>
                                <th>Registry link</th>
                                <th>Approval</th>
                                <th class="text-center">Roster</th>
                                <th>Outbox</th>
                                <th>Verdict</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($deviceDiagnoses as $report)
                                <tr>
                                    <td class="font-medium">{{ $report['device_id'] ?? '—' }}</td>
                                    <td>{{ $report['link'] ?? '—' }}</td>
                                    <td>
                                        @if ($report['approved'] ?? false)
                                            <span class="ui-badge-success">open</span>
                                        @else
                                            <span class="ui-badge-danger">blocked</span>
                                        @endif
                                    </td>
                                    <td class="text-center">{{ $report['roster'] ?? 0 }}</td>
                                    <td>
                                        @if (($report['outbox'] ?? []) === [])
                                            <span class="text-[color:var(--ink-3)]">none</span>
                                        @else
                                            {{ collect($report['outbox'])->map(fn ($count, $status) => $status.'='.$count)->implode(' · ') }}
                                        @endif
                                    </td>
                                    <td>
                                        <span class="font-medium">{{ $report['verdict'] ?? '—' }}</span>
                                        @if (! empty($report['action']))
                                            <p class="mt-0.5 text-[11px] text-[color:var(--ink-3)]">{{ $report['action'] }}</p>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.card>
        </div>
    @endif

    <div class="mt-4">
        <x-ui.card title="What can cross a device boundary" icon="info">
            <div class="overflow-x-auto">
                <table class="ui-table">
                    <thead>
                        <tr>
                            <th>Credential</th>
                            <th class="text-center">Same vendor</th>
                            <th class="text-center">Cross vendor</th>
                            <th>Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($capabilities as $row)
                            <tr>
                                <td class="font-medium">{{ $row['credential'] }}</td>
                                <td class="text-center">
                                    <x-ui.badge :variant="$row['same_vendor'] ? 'success' : 'neutral'">{{ $row['same_vendor'] ? 'Yes' : 'No' }}</x-ui.badge>
                                </td>
                                <td class="text-center">
                                    <x-ui.badge :variant="$row['cross_vendor'] ? 'success' : 'neutral'">{{ $row['cross_vendor'] ? 'Yes' : 'No' }}</x-ui.badge>
                                </td>
                                <td class="text-xs text-[color:var(--ink-3)]">{{ $row['note'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-2 text-[11px] text-[color:var(--ink-3)]">
                Faces and fingerprints are propagated only to devices of the same vendor and model. Cross-vendor conversion is not possible.
            </p>
        </x-ui.card>
    </div>

    {{--
        Face capture from the operator's own camera.

        wire:ignore keeps Livewire from re-rendering the subtree while the camera
        is live — a morph would replace the <video> element and drop the stream.
        The MediaStream lives on the element (srcObject), never in Alpine state:
        a stream wrapped in a reactive proxy does not behave.
    --}}
    @if ($capturingEmployeeId !== null)
        {{-- Everything lives in one overlay: the terminal selector used to be a
             sibling above the card, which made clicking it a click *outside*
             `@click.outside="close()"` — the modal closed on the first click.
             The selector is also Alpine-only (`x-model`), never `wire:model`,
             because a Livewire round-trip here re-renders while the camera is
             live; each option carries its own reach so the preview is instant. --}}
        <div
            wire:ignore
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4"
            x-data="{
                captured: false,
                sending: false,
                error: '',
                dataUrl: '',
                deviceId: @js((string) ($faceCapture['anchor_id'] ?? '')),
                allPeers: true,

                async start() {
                    this.error = '';
                    this.dataUrl = '';
                    this.captured = false;

                    if (! navigator.mediaDevices || ! navigator.mediaDevices.getUserMedia) {
                        this.error = 'This browser blocks camera access on a non-HTTPS page. Open the app over HTTPS and try again.';
                        return;
                    }

                    try {
                        const stream = await navigator.mediaDevices.getUserMedia({
                            video: { width: { ideal: 640 }, height: { ideal: 480 }, facingMode: 'user' },
                            audio: false,
                        });

                        this.$refs.video.srcObject = stream;
                        await this.$refs.video.play();
                    } catch (e) {
                        this.error = this.describe(e);
                    }
                },

                describe(e) {
                    switch (e && e.name) {
                        case 'NotFoundError':
                        case 'DevicesNotFoundError':
                            return 'No camera was found on this PC.';
                        case 'NotAllowedError':
                        case 'PermissionDeniedError':
                            return 'Camera permission was denied. Allow it in the address bar and try again.';
                        case 'NotReadableError':
                            return 'The camera is in use by another application.';
                        default:
                            return 'The camera could not be started: ' + ((e && e.message) || 'unknown error');
                    }
                },

                stop() {
                    const video = this.$refs.video;
                    const stream = video && video.srcObject;
                    if (stream && stream.getTracks) {
                        stream.getTracks().forEach((track) => track.stop());
                    }
                    if (video) {
                        video.srcObject = null;
                    }
                },

                selectedOption() {
                    const select = this.$refs.deviceSelect;
                    return select && select.selectedOptions.length ? select.selectedOptions[0] : null;
                },

                targetCount() {
                    const option = this.selectedOption();
                    if (! option) {
                        return 0;
                    }

                    return this.allPeers ? parseInt(option.dataset.targetCount || '0', 10) : 1;
                },

                targetNames() {
                    const option = this.selectedOption();
                    if (! option) {
                        return '';
                    }

                    return this.allPeers ? (option.dataset.targetNames || '') : (option.dataset.selfName || '');
                },

                anchorModel() {
                    const option = this.selectedOption();
                    return option ? (option.dataset.model || '') : '';
                },

                modelKnown() {
                    const option = this.selectedOption();
                    return !! option && option.dataset.modelKnown === '1';
                },

                skippedNames() {
                    const option = this.selectedOption();
                    return option ? (option.dataset.skippedNames || '') : '';
                },

                capture() {
                    const video = this.$refs.video;
                    const canvas = this.$refs.canvas;

                    if (! video.videoWidth || ! video.videoHeight) {
                        this.error = 'The camera has not produced a frame yet. Wait a moment and try again.';
                        return;
                    }

                    // Downscale to a 640px long edge: small payload, and closer to
                    // what a terminal expects for an FDSetUp upload.
                    const scale = Math.min(1, 640 / Math.max(video.videoWidth, video.videoHeight));
                    canvas.width = Math.round(video.videoWidth * scale);
                    canvas.height = Math.round(video.videoHeight * scale);
                    canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);

                    this.dataUrl = canvas.toDataURL('image/jpeg', 0.85);
                    this.captured = true;
                    this.error = '';
                    this.stop();
                },

                retake() {
                    this.start();
                },

                send() {
                    if (this.dataUrl === '' || this.sending) {
                        return;
                    }

                    if (this.deviceId === '') {
                        this.error = 'Choose the terminal this face is for.';
                        return;
                    }

                    this.sending = true;
                    $wire.saveCapturedFace({{ (int) $capturingEmployeeId }}, this.dataUrl, parseInt(this.deviceId, 10), this.allPeers);
                },

                close() {
                    this.stop();
                    $wire.cancelFaceCapture();
                },

                destroy() {
                    this.stop();
                },
            }"
            x-init="start()"
            @keydown.escape.window="close()"
            @click.self="close()"
        >
            <div class="ui-card w-full max-w-lg p-5">
                <div class="mb-3 flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-sm font-semibold text-[color:var(--ink)]">Capture face</h2>
                        <p class="mt-1 text-[11px] text-[color:var(--ink-3)]">
                            Sends a JPEG to the approved Hikvision terminals. It is never sent to a ZKTeco terminal.
                        </p>
                    </div>
                    <button type="button" class="ui-btn-ghost ui-btn-xs" @click="close()">Close</button>
                </div>

                {{-- Target terminal. Inside the card and Alpine-bound: changing it
                     must never close the dialog or trigger a round-trip. --}}
                <div class="mb-4 rounded-lg border border-[color:var(--border)] bg-[color:var(--surface-2)] p-3">
                    <label class="block text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]" for="faceCaptureDeviceId">
                        Face is for this terminal
                    </label>
                    <select
                        x-ref="deviceSelect"
                        id="faceCaptureDeviceId"
                        class="ui-input mt-1 w-full"
                        x-model="deviceId"
                    >
                        <option value="">Select a terminal…</option>
                        @foreach (($faceCapture['candidates'] ?? []) as $candidate)
                            <option
                                value="{{ $candidate['id'] }}"
                                data-model="{{ $candidate['model'] }}"
                                data-model-known="{{ $candidate['model_known'] ? '1' : '0' }}"
                                data-self-name="{{ $candidate['self_name'] }}"
                                data-target-count="{{ $candidate['target_count'] }}"
                                data-target-names="{{ implode(', ', $candidate['target_names']) }}"
                                data-skipped-names="{{ implode(', ', $candidate['skipped_names']) }}"
                            >{{ $candidate['name'] }} — {{ $candidate['model'] }}</option>
                        @endforeach
                    </select>

                    <p class="mt-2 text-[11px]" style="color:#f59e0b;" x-show="deviceId === ''">
                        Pick the terminal this face is for. A face photo only loads on devices of the same model.
                    </p>
                    <p class="mt-2 text-[11px] text-[color:var(--ink-3)]" x-show="deviceId !== ''">
                        Model <span class="font-medium" x-text="anchorModel()"></span> —
                        will reach <span x-text="targetCount()"></span> terminal(s):
                        <span x-text="targetNames() || 'none'"></span>.
                        <span style="color:#f59e0b;" x-show="! modelKnown()">
                            This terminal reports no model, so only it is included — set the model to reach same-model peers.
                        </span>
                        <span style="color:#f59e0b;" x-show="modelKnown() && skippedNames() !== ''">
                            Skipped (other model): <span x-text="skippedNames()"></span>.
                        </span>
                    </p>

                    @if ($canManageModels)
                        <button
                            type="button"
                            class="ui-btn-ghost ui-btn-xs mt-2"
                            x-show="deviceId !== ''"
                            x-on:click="$wire.openModelRegistration(parseInt(deviceId, 10))"
                        >
                            Register this terminal's model…
                        </button>
                    @endif

                    <label class="mt-3 flex items-start gap-2 text-[11px] text-[color:var(--ink-2)]" x-show="deviceId !== ''">
                        <input type="checkbox" x-model="allPeers" :disabled="! modelKnown()" class="mt-0.5">
                        <span>
                            Send to all
                            <span class="font-medium" x-text="selectedOption() ? selectedOption().dataset.targetCount : '0'"></span>
                            terminal(s) of the same model in one go — not only the one picked above.
                            <span style="color:#f59e0b;" x-show="! modelKnown()">
                                Unavailable here: this terminal reports no model, so only it will receive the face.
                            </span>
                        </span>
                    </label>
                </div>

                <div class="relative overflow-hidden rounded-lg bg-black">
                    <video
                        x-ref="video"
                        x-show="! captured"
                        autoplay
                        playsinline
                        muted
                        class="h-64 w-full -scale-x-100 object-cover"
                    ></video>

                    <img
                        x-ref="preview"
                        x-show="captured"
                        :src="dataUrl"
                        alt="Captured face"
                        class="h-64 w-full object-contain"
                    />

                    <canvas x-ref="canvas" class="hidden"></canvas>
                </div>

                <p
                    x-show="error !== ''"
                    x-text="error"
                    class="mt-3 rounded border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2 text-[11px] text-[color:var(--danger-ink,#b91c1c)]"
                ></p>

                <p class="mt-3 text-[11px] text-[color:var(--ink-3)]">
                    Look straight at the camera in even light, without a mask. A terminal accepting the
                    upload is not proof it recognises the person — verify that on the terminal afterwards.
                </p>

                <div class="mt-4 flex items-center justify-end gap-2">
                    <template x-if="! captured">
                        <button type="button" class="ui-btn ui-btn-xs" @click="capture()" :disabled="error !== ''">Take photo</button>
                    </template>
                    <template x-if="captured">
                        <div class="flex items-center gap-2">
                            <button type="button" class="ui-btn-ghost ui-btn-xs" @click="retake()" :disabled="sending">Retake</button>
                            <button type="button" class="ui-btn ui-btn-xs" @click="send()" :disabled="sending">
                                <span x-show="! sending">Send to terminals</span>
                                <span x-show="sending">Sending…</span>
                            </button>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    @endif

    {{-- ── Register a terminal's model: the fallback when device_info never
         answers, and the thing that switches same-model fan-out on ── --}}
    @if ($modelRegistry !== null)
        <div
            class="fixed inset-0 flex items-center justify-center bg-black/60 p-4"
            style="z-index: 50;"
            wire:key="model-dialog"
            x-data
            @keydown.escape.window="$wire.closeModelRegistration()"
            @click.self="$wire.closeModelRegistration()"
        >
            <div class="ui-card w-full max-w-2xl p-5">
                <div class="mb-3 flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-sm font-semibold text-[color:var(--ink)]">Register device model</h2>
                        <p class="mt-1 text-[11px] text-[color:var(--ink-3)]">
                            Vendor <span class="font-medium">{{ $modelRegistry['vendor'] }}</span>.
                            Every terminal of one model shares face photos; a model never crosses vendors.
                        </p>
                    </div>
                    <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="closeModelRegistration">Close</button>
                </div>

                <div class="max-h-56 overflow-y-auto rounded-lg border border-[color:var(--border)]">
                    @forelse ($modelRegistry['devices'] as $device)
                        <label
                            class="flex cursor-pointer items-start gap-3 border-b border-[color:var(--border)] px-3 py-2 text-xs last:border-b-0"
                            wire:key="model-device-{{ $device['id'] }}"
                        >
                            <input
                                type="checkbox"
                                class="mt-0.5"
                                value="{{ $device['id'] }}"
                                wire:model="modelDialogDeviceIds"
                            >
                            <span class="flex-1">
                                <span class="font-medium text-[color:var(--ink)]">{{ $device['name'] }}</span>
                                <span class="ml-2 text-[11px] text-[color:var(--ink-3)]">
                                    {{ $device['model'] ?? 'model unknown' }}
                                    @if ($device['model'] !== null)
                                        · {{ $device['source'] === 'manual' ? 'registered by an operator' : 'reported by the terminal' }}
                                    @endif
                                    · device-info: {{ $device['device_info'] ?? 'never requested' }}
                                </span>
                            </span>
                        </label>
                    @empty
                        <p class="px-3 py-4 text-xs text-[color:var(--ink-3)]">
                            No {{ $modelRegistry['vendor'] }} terminal is in scope.
                        </p>
                    @endforelse
                </div>

                <div class="mt-4">
                    <label class="block text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]" for="modelDialogModelId">
                        Model
                    </label>
                    <select id="modelDialogModelId" class="ui-input mt-1 w-full" wire:model="modelDialogModelId">
                        <option value="">Select a model…</option>
                        @foreach ($modelRegistry['models'] as $model)
                            <option value="{{ $model['id'] }}">{{ $model['name'] }}</option>
                        @endforeach
                    </select>
                    <button type="button" class="ui-btn-ghost ui-btn-xs mt-2" wire:click="openNewModelDialog">
                        Register a new model…
                    </button>
                </div>

                <p class="mt-3 text-[11px] text-[color:var(--ink-3)]">
                    Registering a model also enables same-model biometric propagation for these terminals —
                    a template harvested on one terminal will be offered to its peers.
                </p>

                <div class="mt-4 flex items-center justify-end gap-2">
                    <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="closeModelRegistration">Cancel</button>
                    <button type="button" class="ui-btn ui-btn-xs" wire:click="assignModelToDevices">Register model</button>
                </div>
            </div>
        </div>
    @endif

    {{-- ── Nested: add an entry to the catalogue, then it becomes selectable ── --}}
    @if ($modelRegistry !== null && $newModelDialogOpen)
        <div
            class="fixed inset-0 flex items-center justify-center bg-black/70 p-4"
            style="z-index: 70;"
            wire:key="new-model-dialog"
            x-data
            @keydown.escape.window="$wire.closeNewModelDialog()"
            @click.self="$wire.closeNewModelDialog()"
        >
            <div class="ui-card w-full max-w-md p-5">
                <h2 class="text-sm font-semibold text-[color:var(--ink)]">Register a new model</h2>
                <p class="mt-1 text-[11px] text-[color:var(--ink-3)]">
                    Vendor <span class="font-medium">{{ $modelRegistry['vendor'] }}</span> — a model is stored
                    once per vendor, so re-entering the same name selects the existing entry.
                </p>

                <div class="mt-4">
                    <label class="block text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]" for="newModelName">
                        Model name
                    </label>
                    <input id="newModelName" type="text" class="ui-input mt-1 w-full" wire:model="newModelName" placeholder="e.g. DS-K1T343EFWX">
                </div>

                <div class="mt-3">
                    <label class="block text-[11px] font-semibold uppercase tracking-wide text-[color:var(--ink-3)]" for="newModelNotes">
                        Notes (optional)
                    </label>
                    <textarea id="newModelNotes" class="ui-input mt-1 w-full" rows="2" wire:model="newModelNotes"></textarea>
                </div>

                <div class="mt-4 flex items-center justify-end gap-2">
                    <button type="button" class="ui-btn-ghost ui-btn-xs" wire:click="closeNewModelDialog">Cancel</button>
                    <button type="button" class="ui-btn ui-btn-xs" wire:click="registerModel">Add to catalogue</button>
                </div>
            </div>
        </div>
    @endif
</div>
