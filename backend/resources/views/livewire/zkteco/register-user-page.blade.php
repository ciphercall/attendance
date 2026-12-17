@php
    $selectionRows = [
        [
            'label' => 'Sector',
            'icon' => 'building',
            'value' => trim((string) $sector_search) !== '' ? $sector_search : null,
            'fallback' => 'Not selected',
        ],
        [
            'label' => 'Approved device',
            'icon' => 'cpu',
            'value' => trim((string) $device_search) !== '' ? $device_search : (trim((string) $device_sn) !== '' ? $device_sn : null),
            'fallback' => 'Not selected',
        ],
        [
            'label' => 'Employee',
            'icon' => 'user',
            'value' => $is_new_user
                ? 'New user' . (trim((string) ($new_user_name ?: $employee_search)) !== '' ? ': ' . trim((string) ($new_user_name ?: $employee_search)) : '')
                : (trim((string) $employee_label) !== '' ? $employee_label : (trim((string) $employee_search) !== '' ? $employee_search : null)),
            'fallback' => 'Not selected',
        ],
        [
            'label' => 'PIN',
            'icon' => 'fingerprint',
            'value' => $pendingPin !== null
                ? (string) $pendingPin
                : ($is_new_user
                    ? ($manual_pin !== null && $manual_pin > 0 ? (string) $manual_pin : 'Auto-assigned')
                    : ($employee_id > 0 ? (string) $employee_id : null)),
            'fallback' => '—',
        ],
    ];
@endphp

<div class="app-page zk-fade-in">
    <x-ui.page-header
        eyebrow="ZKTeco"
        title="Register Device Users"
        description="Queue ERP employees or brand-new users onto an approved ZKTeco device, then follow the command queue until the device acknowledges it."
    >
        <x-slot:actions>
            <x-ui.button variant="secondary" size="sm" icon="refresh" wire:click="retryErpLoad">Retry ERP load</x-ui.button>
            <x-ui.button variant="ghost" size="sm" icon="dashboard" href="{{ route('zkteco.dashboard') }}">Dashboard</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.card body-class="!p-2">
        <x-zkteco.page-nav :inline="true" class="w-full flex-wrap border-0 bg-transparent p-0 shadow-none" />
    </x-ui.card>

    <div class="ui-kpi-grid">
        <x-ui.stat-card label="Registered" :value="$stats['registered']" meta="total device users" icon="users" accent="violet" />
        <x-ui.stat-card label="Pending" :value="$stats['pending']" meta="awaiting device" icon="clock" accent="amber" />
        <x-ui.stat-card label="Sent" :value="$stats['sent']" meta="commands dispatched" icon="send" accent="cyan" />
        <x-ui.stat-card label="Acknowledged" :value="$stats['acked']" meta="commands confirmed" icon="check-circle" accent="emerald" />
    </div>

    <div class="grid grid-cols-1 items-start gap-4 xl:grid-cols-3">
        <div class="xl:col-span-2">
            <x-ui.card
                title="Register users wizard"
                :subtitle="match ($step) { 1 => 'Select employee and target device', 2 => 'Monitoring device command queue', default => 'Registration finished' }"
                icon="user-plus"
            >
                @if ($sectorStatus !== 'ok' || ($employeeStatus !== 'ok' && $employeeStatus !== 'sector_filter_unavailable' && ! ($employeeStatus === 'no_results' && $this->showNewUserOption)))
                    <div class="mb-4 space-y-2">
                        <x-ui.erp-status
                            :status="$sectorStatus"
                            subject="Sector list"
                            :message="match (true) {
                                $sectorStatus === 'missing_session_token' => 'ERP session not available',
                                $sectorStatus === 'fetch_failed' && blank(session('erp.auth.token')) => 'ERP session not available',
                                $sectorStatus === 'fetch_failed' => 'ERP sectors unavailable',
                                default => null,
                            }"
                        />
                        <x-ui.erp-status
                            :status="$employeeStatus"
                            subject="Employee lookup"
                            :message="match (true) {
                                $employeeStatus === 'missing_session_token' => 'ERP session not available',
                                $employeeStatus === 'fetch_failed' && blank(session('erp.auth.token')) => 'ERP session not available',
                                $employeeStatus === 'fetch_failed' => 'ERP sectors unavailable',
                                default => null,
                            }"
                        />
                        @if ($employeeStatus === 'no_results' && ! $this->showNewUserOption)
                            <div class="flex items-start gap-2 rounded-xl border border-[color:var(--border)] bg-[color:var(--warning-soft)] px-3 py-2 text-xs text-[color:var(--warning-ink)]">
                                <x-ui.icon name="alert-triangle" class="mt-0.5 h-4 w-4 shrink-0" />
                                <span>No employees match this sector or search term</span>
                            </div>
                        @endif
                        @if ($sectorStatus === 'fetch_failed' || $employeeStatus === 'fetch_failed')
                            <x-ui.button variant="secondary" size="sm" icon="refresh" wire:click="retryErpLoad">Retry ERP load</x-ui.button>
                        @endif
                    </div>
                @endif

                <x-zkteco.wizard-steps :current="$step" class="!mb-4" />

                <div class="zk-step-panel">
                    @if ($step === 1)
                        <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                            <div data-filter-combobox wire:key="register-sector-{{ $sector_id }}">
                                <x-zkteco.typable-combobox
                                    label="Sector"
                                    search-wire-model="sector_search"
                                    placeholder="Click to browse or type to narrow"
                                    :show-clear="trim($sector_search) !== '' || $sector_id > 0"
                                    clear-action="clearSector"
                                    :has-options="count($sectorOptions) > 0"
                                    :client-side-search="true"
                                    :initial-search="$sector_search"
                                >
                                    @foreach ($sectorOptions as $sector)
                                        @php
                                            $sectorName = (string) ($sector['name'] ?? '');
                                            $sectorCode = $sector['sectorCode'] ?? null;
                                            $sectorLabel = $sectorCode !== null && $sectorCode !== ''
                                                ? $sectorName.' ('.$sectorCode.')'
                                                : $sectorName;
                                        @endphp
                                        <li x-show="matchesSearch(@js($sectorName.' '.($sectorCode ?? '')))">
                                            <button
                                                type="button"
                                                wire:click="selectSector({{ $sector['id'] }}, @js($sectorLabel))"
                                                @click="open = false; search = @js($sectorLabel)"
                                                class="block w-full px-3 py-2 text-left text-sm text-[color:var(--ink)] hover:bg-[color:var(--surface-2)]"
                                            >
                                                <span class="font-medium">{{ $sectorName }}</span>
                                                @if ($sectorCode !== null && $sectorCode !== '')
                                                    <span class="ml-1 font-mono text-xs text-[color:var(--ink-3)]">({{ $sectorCode }})</span>
                                                @endif
                                            </button>
                                        </li>
                                    @endforeach
                                </x-zkteco.typable-combobox>
                            </div>

                            <div data-filter-combobox wire:key="register-device-{{ $sector_id }}-{{ $device_sn }}">
                                <x-zkteco.typable-combobox
                                    label="Approved device"
                                    search-wire-model="device_search"
                                    placeholder="{{ $sector_id <= 0 ? 'Select a sector first' : 'Click to browse or type to narrow' }}"
                                    :disabled="$sector_id <= 0"
                                    :show-clear="trim($device_search) !== '' || $device_sn !== ''"
                                    clear-action="clearDevice"
                                    :has-options="count($deviceOptions) > 0"
                                    :client-side-search="true"
                                    :initial-search="$device_search"
                                >
                                    @foreach ($deviceOptions as $device)
                                        <li x-show="matchesSearch(@js($device['search']))">
                                            <button
                                                type="button"
                                                wire:click="selectDevice(@js($device['sn']), @js($device['label']))"
                                                @click="open = false; search = @js($device['label'])"
                                                class="block w-full px-3 py-2 text-left text-sm text-[color:var(--ink)] hover:bg-[color:var(--surface-2)]"
                                            >
                                                <span class="font-medium">{{ $device['label'] }}</span>
                                                <span class="ml-1 font-mono text-xs text-[color:var(--ink-3)]">{{ $device['sn'] }}</span>
                                            </button>
                                        </li>
                                    @endforeach
                                </x-zkteco.typable-combobox>
                            </div>

                            <div class="md:col-span-2" data-filter-combobox wire:key="register-employee-{{ $sector_id }}-{{ $employee_id }}-{{ $is_new_user ? 'new' : 'erp' }}">
                                <x-zkteco.typable-combobox
                                    label="Employee"
                                    search-wire-model="employee_search"
                                    placeholder="{{ $sector_id <= 0 ? 'Select a sector first' : 'Click to browse or type to narrow' }}"
                                    :disabled="$sector_id <= 0 || $is_new_user"
                                    :show-clear="trim($employee_search) !== '' || $employee_id > 0 || $is_new_user"
                                    clear-action="clearEmployeeSelection"
                                    open-action="ensureEmployeeOptions"
                                    :has-options="count($employeeOptions) > 0 || $this->showNewUserOption"
                                    :client-side-search="true"
                                    :wire-sync-on-input="true"
                                    :initial-search="$employee_search"
                                >
                                    @foreach ($employeeOptions as $employee)
                                        @php
                                            $label = $employee['name'].' ('.($employee['emp_code'] ?? 'emp-'.$employee['id']).')';
                                            if (! empty($employee['designation'])) {
                                                $label .= ' · '.$employee['designation'];
                                            }
                                            $searchBlob = strtolower(implode(' ', array_filter([
                                                $employee['name'] ?? '',
                                                $employee['emp_code'] ?? '',
                                                (string) ($employee['id'] ?? ''),
                                                $employee['designation'] ?? '',
                                            ])));
                                        @endphp
                                        <li x-show="matchesSearch(@js($searchBlob))">
                                            <button
                                                type="button"
                                                wire:click="selectEmployee({{ $employee['id'] }}, @js($label), @js($employee['name']))"
                                                @click="open = false; search = @js($label)"
                                                class="block w-full px-3 py-2 text-left text-sm text-[color:var(--ink)] hover:bg-[color:var(--surface-2)]"
                                            >
                                                <span class="font-medium">{{ $employee['name'] }}</span>
                                                <span class="ml-1 font-mono text-xs text-[color:var(--ink-3)]">{{ $employee['emp_code'] ?? 'PIN '.$employee['id'] }}</span>
                                                @if (! empty($employee['designation']))
                                                    <span class="block text-[11px] text-[color:var(--ink-3)]">{{ $employee['designation'] }}</span>
                                                @endif
                                            </button>
                                        </li>
                                    @endforeach
                                    @if ($this->showNewUserOption)
                                        <li class="border-t border-[color:var(--border)]">
                                            <button
                                                type="button"
                                                wire:click="selectNewUser"
                                                @click="open = false"
                                                class="block w-full px-3 py-2 text-left text-sm font-medium text-[color:var(--brand)] hover:bg-[color:var(--brand-soft)]"
                                            >
                                                Register new user: {{ trim($employee_search) }}
                                            </button>
                                        </li>
                                    @endif
                                </x-zkteco.typable-combobox>
                            </div>

                            @if ($is_new_user)
                                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 md:col-span-2">
                                    <x-ui.field label="Display name" for="new_user_name" hint="Optional — falls back to the typed name.">
                                        <x-ui.input id="new_user_name" wire:model.defer="new_user_name" type="text" placeholder="Display name (optional)" />
                                    </x-ui.field>
                                    <x-ui.field label="PIN" for="manual_pin" hint="Optional — auto-assigned if blank." :error="$errors->first('manual_pin')">
                                        <x-ui.input id="manual_pin" wire:model.defer="manual_pin" type="number" min="1" max="999999" placeholder="PIN (optional)" />
                                    </x-ui.field>
                                </div>
                            @else
                                <div class="md:col-span-2">
                                    <x-ui.field label="Display name" for="employee_name" hint="Pre-filled from ERP when an employee is selected.">
                                        <input id="employee_name" wire:model.defer="name" type="text" placeholder="Display name (optional)" class="ui-input" @disabled($employee_id <= 0)>
                                    </x-ui.field>
                                </div>
                            @endif
                        </div>

                        @if ($sector_id <= 0)
                            <p class="ui-hint mt-3">Select a sector first to load devices and employees.</p>
                        @elseif ($device_sn === '')
                            <p class="ui-hint mt-3">Select an approved device for the chosen sector.</p>
                        @else
                            <p class="ui-hint mt-3">Browse or type to find an employee from ERP, or register a new user when no match is found. ERP employees use PIN from employee code (e.g. emp-1904 → 1904). New users get the next available global PIN unless you specify one.</p>
                        @endif

                        @if ($employeeStatus === 'sector_filter_unavailable')
                            <div class="mt-3 flex items-start gap-2 rounded-xl border border-[color:var(--border)] bg-[color:var(--warning-soft)] px-3 py-2 text-[11px] text-[color:var(--warning-ink)]">
                                <x-ui.icon name="alert-triangle" class="mt-0.5 h-4 w-4 shrink-0" />
                                <span>
                                    Sector filter unavailable — using legacy employee list. Verify the correct person before registering, or ensure ERP exposes <span class="font-mono">GET /api/v1/getEmployeeListSearchinfo</span>.
                                </span>
                            </div>
                        @endif

                        @if ($this->isUpdateOnDevice)
                            <div class="mt-3 flex items-start gap-2 rounded-xl border border-[color:var(--border)] bg-[color:var(--brand-soft)] px-3 py-2 text-[11px] text-[color:var(--brand-ink)]">
                                <x-ui.icon name="info" class="mt-0.5 h-4 w-4 shrink-0" />
                                <span>This employee is already registered on the selected device. Submitting will update their record and re-sync to the device.</span>
                            </div>
                        @endif

                        <div class="mt-5 flex flex-wrap items-center gap-2">
                            <x-ui.button icon="user-plus" wire:click="register" :disabled="! $this->canSubmitRegistration">
                                {{ $this->isUpdateOnDevice ? 'Update on Device' : 'Register & Sync' }}
                            </x-ui.button>
                            <x-ui.button variant="secondary" icon="refresh" wire:click="syncDevice">Sync device users</x-ui.button>
                        </div>
                    @elseif ($step === 2)
                        <div wire:poll.2s="checkCommandProgress" class="space-y-4">
                            <div class="flex flex-wrap items-center gap-2 rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-3 py-2 text-sm text-[color:var(--ink-2)]">
                                <x-ui.icon name="send" class="h-4 w-4 shrink-0 text-[color:var(--brand)]" />
                                <span>
                                    Tracking queue for device
                                    <span class="font-mono font-medium text-[color:var(--ink)]">{{ $pendingDeviceSn }}</span>
                                    and PIN
                                    <span class="font-mono font-medium text-[color:var(--ink)]">{{ $pendingPin }}</span>.
                                </span>
                                <span wire:loading wire:target="checkCommandProgress" class="ml-auto">
                                    <x-ui.skeleton class="h-3 w-16" />
                                </span>
                            </div>

                            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                <x-ui.stat-card label="Pending" :value="$this->commandSummary['pending']" icon="clock" accent="amber" />
                                <x-ui.stat-card label="Sent" :value="$this->commandSummary['sent']" icon="send" accent="cyan" />
                                <x-ui.stat-card label="Acked" :value="$this->commandSummary['acked']" icon="check-circle" accent="emerald" />
                                <x-ui.stat-card label="Failed" :value="$this->commandSummary['failed']" icon="alert-circle" accent="rose" />
                            </div>

                            <div class="rounded-xl border border-[color:var(--border)]">
                                <div class="flex items-center justify-between gap-2 border-b border-[color:var(--border)] px-3 py-2">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-[color:var(--ink-3)]">Queue activity</p>
                                    <x-ui.badge variant="info" dot>{{ $recentCommands->count() }} recent</x-ui.badge>
                                </div>
                                <div class="divide-y divide-[color:var(--border)]">
                                    @forelse ($recentCommands as $command)
                                        <div class="flex items-center justify-between gap-2 px-3 py-2" wire:key="cmd-{{ $command->id }}">
                                            <span class="truncate pr-2 text-xs text-[color:var(--ink-2)]">{{ $command->command_template }}</span>
                                            <x-ui.badge :variant="match($command->status) {
                                                'acked' => 'success',
                                                'failed' => 'danger',
                                                'sent' => 'info',
                                                default => 'warning',
                                            }">{{ $command->status }}</x-ui.badge>
                                        </div>
                                    @empty
                                        <p class="px-3 py-4 text-center text-xs text-[color:var(--ink-3)]">Waiting for command queue updates…</p>
                                    @endforelse
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-2">
                                <x-ui.button variant="secondary" icon="refresh" wire:click="syncDevice">Retry sync</x-ui.button>
                                <x-ui.button variant="ghost" icon="rotate-ccw" wire:click="resetWizard">Cancel &amp; reset</x-ui.button>
                            </div>
                        </div>
                    @else
                        <div class="space-y-4 py-2 text-center">
                            <span class="mx-auto flex h-14 w-14 items-center justify-center rounded-full border border-[color:var(--border)] bg-[color:var(--success-soft)] text-[color:var(--success)]">
                                <x-ui.icon name="check" class="h-7 w-7" />
                            </span>
                            <div>
                                <p class="text-lg font-semibold text-[color:var(--success-ink)]">Registration completed</p>
                                <p class="mt-1 text-sm text-[color:var(--ink-3)]">Device {{ $pendingDeviceSn }} acknowledged the command queue.</p>
                            </div>
                            <div class="flex flex-wrap justify-center gap-2">
                                <x-ui.button icon="dashboard" href="{{ route('zkteco.dashboard') }}">Go to Dashboard</x-ui.button>
                                <x-ui.button variant="secondary" icon="rotate-ccw" wire:click="resetWizard">Register Another</x-ui.button>
                            </div>
                        </div>
                    @endif
                </div>
            </x-ui.card>
        </div>

        <aside class="xl:col-span-1">
            <x-ui.card title="Selection summary" icon="clipboard" class="xl:sticky xl:top-4">
                <x-slot:actions>
                    <x-ui.badge :variant="match ($step) { 1 => 'neutral', 2 => 'warning', default => 'success' }" dot>
                        {{ match ($step) { 1 => 'Ready', 2 => 'Awaiting device', default => 'Complete' } }}
                    </x-ui.badge>
                </x-slot:actions>

                <dl class="space-y-3">
                    @foreach ($selectionRows as $row)
                        <div class="flex items-start justify-between gap-3">
                            <dt class="flex items-center gap-2 text-xs font-medium text-[color:var(--ink-3)]">
                                <x-ui.icon :name="$row['icon']" class="h-3.5 w-3.5 shrink-0" />
                                {{ $row['label'] }}
                            </dt>
                            <dd class="min-w-0 text-right text-sm font-medium {{ $row['value'] ? 'text-[color:var(--ink)]' : 'text-[color:var(--ink-3)]' }}">
                                <span class="block truncate" title="{{ $row['value'] ?? $row['fallback'] }}">{{ $row['value'] ?? $row['fallback'] }}</span>
                            </dd>
                        </div>
                    @endforeach
                </dl>

                <div class="mt-4 border-t border-[color:var(--border)] pt-3">
                    <div class="flex items-center justify-between gap-2">
                        <p class="ui-label !mb-0">Command queue</p>
                        @if ($pendingPin !== null)
                            <x-ui.badge variant="brand">PIN {{ $pendingPin }}</x-ui.badge>
                        @endif
                    </div>
                    <div class="mt-2 grid grid-cols-2 gap-2">
                        <div class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-2.5 py-2">
                            <p class="text-[11px] font-medium uppercase tracking-wide text-[color:var(--ink-3)]">Pending</p>
                            <p class="text-sm font-semibold text-[color:var(--warning-ink)]">{{ $this->commandSummary['pending'] }}</p>
                        </div>
                        <div class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-2.5 py-2">
                            <p class="text-[11px] font-medium uppercase tracking-wide text-[color:var(--ink-3)]">Sent</p>
                            <p class="text-sm font-semibold text-[color:var(--info-ink)]">{{ $this->commandSummary['sent'] }}</p>
                        </div>
                        <div class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-2.5 py-2">
                            <p class="text-[11px] font-medium uppercase tracking-wide text-[color:var(--ink-3)]">Acked</p>
                            <p class="text-sm font-semibold text-[color:var(--success-ink)]">{{ $this->commandSummary['acked'] }}</p>
                        </div>
                        <div class="rounded-xl border border-[color:var(--border)] bg-[color:var(--surface-2)] px-2.5 py-2">
                            <p class="text-[11px] font-medium uppercase tracking-wide text-[color:var(--ink-3)]">Failed</p>
                            <p class="text-sm font-semibold text-[color:var(--danger-ink)]">{{ $this->commandSummary['failed'] }}</p>
                        </div>
                    </div>
                </div>

                <x-slot:footer>
                    <p class="ui-hint !mt-0">ERP employees sync the device PIN to the employee code. New users receive the next free global PIN.</p>
                </x-slot:footer>
            </x-ui.card>
        </aside>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <h2 class="text-sm font-semibold text-[color:var(--ink)]">Registered device users</h2>
            <p class="text-xs text-[color:var(--ink-3)]">Users synced to approved devices</p>
        </div>
        <x-ui.badge variant="neutral">{{ $rowTotal }} total</x-ui.badge>
    </div>

    <x-ui.data-table
        :columns="8"
        :isEmpty="count($rows) === 0"
        empty-title="No registered device users yet"
        empty-description="Register an employee above; the row appears here once the device acknowledges the command."
        empty-icon="users"
    >
        <x-slot:head>
            <tr>
                <th>User</th>
                <th>PIN</th>
                <th>Device</th>
                <th>Vendor</th>
                <th>Privilege</th>
                <th>Sync</th>
                <th>Registered</th>
                <th class="text-right">Actions</th>
            </tr>
        </x-slot:head>

        @foreach ($rows as $row)
            <tr wire:key="user-{{ $row['vendor'] }}-{{ $row['id'] }}">
                <td>
                    <div class="flex items-center gap-2.5">
                        <x-ui.avatar :name="$row['name']" size="sm" />
                        <div>
                            <p class="font-medium text-[color:var(--ink)]">{{ $row['name'] }}</p>
                            <p class="text-xs text-[color:var(--ink-3)]">Emp #{{ $row['employee_id'] }}</p>
                        </div>
                    </div>
                </td>
                <td class="font-mono text-[color:var(--ink-2)]">{{ $row['pin'] }}</td>
                <td class="text-[color:var(--ink-2)]">{{ $row['device'] }}</td>
                <td>
                    <x-ui.badge :variant="$row['vendor'] === 'hikvision' ? 'info' : 'neutral'">
                        {{ $row['vendor'] === 'hikvision' ? 'Hikvision' : 'ZKTeco' }}
                    </x-ui.badge>
                </td>
                <td class="text-[color:var(--ink-2)]">{{ $row['privilege'] }}</td>
                <td>
                    <x-ui.badge :variant="$row['status'] === 'active' ? 'success' : 'warning'">
                        {{ $row['status'] }}
                    </x-ui.badge>
                </td>
                <td class="text-[color:var(--ink-3)]">{{ optional($row['registered_at'])->format('Y-m-d H:i') }}</td>
                <td class="text-right">
                    @if ($row['vendor'] === 'zkteco')
                        <x-ui.action-menu label="User actions">
                            <x-ui.action-menu-item icon="edit" wire-click="editUser({{ $row['id'] }})">Edit</x-ui.action-menu-item>
                            <x-ui.action-menu-item :danger="true" icon="trash" wire-click="deleteUser({{ $row['id'] }})">Delete</x-ui.action-menu-item>
                        </x-ui.action-menu>
                    @else
                        <span class="text-xs text-[color:var(--ink-3)]">Managed on device</span>
                    @endif
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>

    @if ($editingUserId)
        <x-ui.modal title="Edit User" subtitle="Update the stored record and queue a re-sync to the device." close="cancelEdit">
            <div class="space-y-3">
                <x-ui.field label="Name" for="editing_name">
                    <x-ui.input id="editing_name" wire:model.defer="editingName" placeholder="Name" />
                </x-ui.field>
                <x-ui.field label="Status" for="editing_status">
                    <x-ui.input id="editing_status" wire:model.defer="editingStatus" placeholder="Status" />
                </x-ui.field>
            </div>
            <x-slot:footer>
                <x-ui.button variant="secondary" wire:click="cancelEdit">Cancel</x-ui.button>
                <x-ui.button icon="check" wire:click="saveUser">Save</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
